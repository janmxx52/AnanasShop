<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Chatbot\ChatbotToolDispatcher;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ChatbotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.key' => 'test-gemini-key',
            'services.gemini.model' => 'test-model',
            'services.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        ]);
    }

    public function test_message_endpoint_calls_product_tool_and_returns_structured_products(): void
    {
        $product = Product::factory()->create([
            'name' => 'Sneaker Trắng',
            'base_price' => 900000,
            'sale_price' => null,
            'is_active' => true,
        ]);
        ProductVariant::factory()->for($product)->create(['size' => '42', 'color' => 'White', 'stock' => 4]);

        Http::fakeSequence()
            ->push(['candidates' => [['content' => [
                'role' => 'model',
                'parts' => [[
                    'functionCall' => [
                        'id' => 'call_search',
                        'name' => 'search_products',
                        'args' => [
                            'keyword' => 'sneaker', 'color' => 'White', 'size' => '42',
                            'max_price' => 1000000, 'in_stock' => true, 'limit' => 3,
                        ],
                    ],
                    'thoughtSignature' => 'opaque-signature',
                ]],
            ]]]])
            ->push(['candidates' => [['content' => [
                'role' => 'model',
                'parts' => [['text' => 'Mình tìm thấy một đôi sneaker trắng còn size 42 phù hợp ngân sách.']],
            ]]]]);

        $response = $this->postJson('/api/chatbot/message', ['message' => 'Tìm sneaker trắng size 42 dưới 1 triệu']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.products.0.id', $product->id)
            ->assertJsonPath('data.products.0.variants.0.stock', 4)
            ->assertJsonPath('data.message', 'Mình tìm thấy một đôi sneaker trắng còn size 42 phù hợp ngân sách.');
        $this->assertNotEmpty($response->headers->get('X-Correlation-ID'));

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/models/test-model:generateContent')
            && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
            && count($request['tools'][0]['functionDeclarations']) === 5
            && $request['tools'][0]['functionDeclarations'][0]['name'] === 'search_products'
            && $request['systemInstruction']['parts'][0]['text'] !== ''
            && $request['generationConfig']['maxOutputTokens'] === 700
            && $request['toolConfig']['functionCallingConfig']['mode'] === 'AUTO');
        Http::assertSent(fn ($request) => $this->requestContainsValidGeminiSchemas($request->body()));
        Http::assertSent(fn ($request) => collect($request['contents'])->contains(fn ($content) => ($content['parts'][0]['functionResponse']['id'] ?? null) === 'call_search'
            && ($content['parts'][0]['functionResponse']['response']['products'][0]['id'] ?? null) === $product->id));
        Http::assertSent(fn ($request) => ($request['contents'][1]['role'] ?? null) === 'model'
            && ($request['contents'][1]['parts'][0]['thoughtSignature'] ?? null) === 'opaque-signature');
    }

    public function test_message_endpoint_completes_after_three_sequential_product_tools(): void
    {
        Log::spy();
        $category = Category::factory()->create([
            'name' => 'Footwear',
            'slug' => 'footwear',
            'is_active' => true,
        ]);
        $product = Product::factory()->for($category)->create([
            'name' => 'School Sneaker',
            'description' => 'Giày sneaker dành cho học sinh.',
            'base_price' => 850000,
            'sale_price' => null,
            'is_active' => true,
        ]);
        ProductVariant::factory()->for($product)->create(['size' => '39', 'color' => 'White', 'stock' => 6]);

        Http::fakeSequence()
            ->push($this->functionCallResponse('search_products', [
                'keyword' => 'học sinh', 'category' => 'footwear', 'max_price' => 1000000, 'limit' => 3,
            ], 'call_search'))
            ->push($this->functionCallResponse('get_product_details', [
                'identifier' => $product->slug,
            ], 'call_details'))
            ->push($this->functionCallResponse('check_product_stock', [
                'identifier' => $product->slug, 'size' => '39',
            ], 'call_stock'))
            ->push(['candidates' => [['content' => [
                'role' => 'model',
                'parts' => [['text' => 'Mình tìm thấy một đôi sneaker trong danh mục giày, phù hợp học sinh và dưới 1 triệu. Size 39 còn hàng.']],
            ]]]]);

        $response = $this->postJson('/api/chatbot/message', [
            'message' => 'Mày hãy tìm đôi giày dành cho học sinh dưới 1 triệu, size 39.',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.products.0.id', $product->id)
            ->assertJsonPath('data.products.0.variants.0.stock', 6)
            ->assertJsonPath('data.message', 'Mình tìm thấy một đôi sneaker trong danh mục giày, phù hợp học sinh và dưới 1 triệu. Size 39 còn hàng.');
        Http::assertSentCount(4);

        Http::assertSent(fn ($request) => collect($request['contents'])->contains(fn ($content) => ($content['parts'][0]['functionResponse']['name'] ?? null) === 'search_products'
            && ($content['parts'][0]['functionResponse']['response']['products'][0]['id'] ?? null) === $product->id));
        Http::assertSent(fn ($request) => collect($request['contents'])->flatMap(fn ($content) => collect($content['parts'] ?? [])
            ->map(fn ($part) => data_get($part, 'functionResponse.name')))
            ->filter()->values()->all() === ['search_products', 'get_product_details', 'check_product_stock']);

        foreach ([
            [1, 'search_products', 'keyword', 'học sinh'],
            [2, 'get_product_details', 'identifier', $product->slug],
            [3, 'check_product_stock', 'size', '39'],
        ] as [$round, $name, $argument, $value]) {
            Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'Chatbot function calls received.'
                && ($context['round'] ?? null) === $round
                && ($context['function_calls'][0]['name'] ?? null) === $name
                && ($context['function_calls'][0]['arguments'][$argument] ?? null) === $value);
        }
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'Chatbot function call completed.'
            && ($context['function_name'] ?? null) === 'search_products'
            && ($context['result_summary']['product_count'] ?? null) === 1
            && ($context['result_summary']['total_matches'] ?? null) === 1);
    }

    public function test_persistent_model_tool_calls_stop_with_diagnostic_runtime_error(): void
    {
        Log::spy();
        Http::fakeSequence()
            ->push($this->functionCallResponse('search_products', ['keyword' => 'giày']))
            ->push($this->functionCallResponse('search_products', ['keyword' => 'giày học sinh']))
            ->push($this->functionCallResponse('search_products', ['keyword' => 'sneaker học sinh']))
            ->push($this->functionCallResponse('search_products', ['keyword' => 'giày đi học']));

        $response = $this->postJson('/api/chatbot/message', ['message' => 'Tìm giày đi học']);

        $response->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Đã xảy ra lỗi nội bộ. Vui lòng thử lại sau.');
        Http::assertSentCount(4);
        $failureContext = null;
        $toolLimitContext = null;
        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) use (&$failureContext) {
            if ($message === 'Chatbot internal pipeline failed.') {
                $failureContext = $context;
            }

            return $message === 'Chatbot internal pipeline failed.';
        });
        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) use (&$toolLimitContext) {
            if ($message === 'Chatbot tool round limit reached before final response.') {
                $toolLimitContext = $context;
            }

            return $message === 'Chatbot tool round limit reached before final response.';
        });
        $this->assertSame('Chatbot exceeded the tool call limit.', $failureContext['exception_message'] ?? null);
        $this->assertStringContainsString('ChatbotService->reply', $failureContext['stack_trace'] ?? '');
        $this->assertSame('tool_limit', $toolLimitContext['stage'] ?? null);
        $this->assertSame('search_products', $toolLimitContext['function_calls'][0]['name'] ?? null);
    }

    private function functionCallResponse(string $name, array $arguments, string $id = 'call_test'): array
    {
        return ['candidates' => [['content' => [
            'role' => 'model',
            'parts' => [[
                'functionCall' => ['id' => $id, 'name' => $name, 'args' => $arguments],
                'thoughtSignature' => "signature-{$id}",
            ]],
        ]]]];
    }

    public function test_existing_gemini_text_generation_method_remains_usable(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => [
            'role' => 'model', 'parts' => [['text' => '  Xin chào  ']],
        ]]]])]);

        $this->assertSame('Xin chào', app(GeminiService::class)->generate('Xin chào'));
        Http::assertSent(fn ($request) => ! isset($request['systemInstruction'])
            && $request['contents'][0]['parts'][0]['text'] === 'Xin chào');
    }

    private function requestContainsValidGeminiSchemas(string $body): bool
    {
        $payload = json_decode($body);
        $declarations = $payload->tools[0]->functionDeclarations ?? null;
        if (! is_array($declarations) || count($declarations) !== 5) {
            return false;
        }

        $names = array_map(fn ($declaration) => $declaration->name ?? null, $declarations);
        if ($names !== [
            'search_products',
            'get_product_details',
            'compare_products',
            'check_product_stock',
            'get_store_information',
        ]) {
            return false;
        }

        foreach ($declarations as $declaration) {
            if (! is_string($declaration->description ?? null)
                || $declaration->description === ''
                || ! is_object($declaration->parameters ?? null)
                || ($declaration->parameters->type ?? null) !== 'OBJECT'
                || ! is_object($declaration->parameters->properties ?? null)
                || ! is_array($declaration->parameters->required ?? null)) {
                return false;
            }

            $properties = (array) $declaration->parameters->properties;
            foreach ($properties as $property) {
                if (! is_object($property) || ! is_string($property->type ?? null)) {
                    return false;
                }
                if (($property->type ?? null) === 'ARRAY'
                    && (! is_object($property->items ?? null) || ! is_string($property->items->type ?? null))) {
                    return false;
                }
                if (isset($property->properties) && ! is_object($property->properties)) {
                    return false;
                }
                if (isset($property->enum) && ! is_array($property->enum)) {
                    return false;
                }
            }

            foreach ($declaration->parameters->required as $requiredName) {
                if (! isset($declaration->parameters->properties->{$requiredName})) {
                    return false;
                }
            }
        }

        $byName = [];
        foreach ($declarations as $declaration) {
            $byName[$declaration->name] = $declaration;
        }

        return isset($byName['search_products']->parameters->properties->keyword)
            && isset($byName['get_product_details']->parameters->properties->identifier)
            && isset($byName['compare_products']->parameters->properties->identifiers->items->type)
            && $byName['compare_products']->parameters->properties->identifiers->items->type === 'STRING'
            && isset($byName['check_product_stock']->parameters->properties->color)
            && count((array) $byName['get_store_information']->parameters->properties) === 0;
    }

    public function test_conversation_history_is_mapped_to_gemini_roles(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => [
            'role' => 'model', 'parts' => [['text' => 'Xin chào!']],
        ]]]])]);

        $this->postJson('/api/chatbot/message', [
            'message' => 'Tiếp tục',
            'history' => [
                ['role' => 'user', 'content' => 'Xin chào'],
                ['role' => 'assistant', 'content' => 'Chào bạn'],
            ],
        ])->assertOk();

        Http::assertSent(fn ($request) => $request['contents'][0]['role'] === 'user'
            && $request['contents'][1]['role'] === 'model'
            && $request['contents'][2]['parts'][0]['text'] === 'Tiếp tục');
    }

    public function test_message_validation_rejects_invalid_roles_and_oversized_messages(): void
    {
        $this->postJson('/api/chatbot/message', [
            'message' => 'Xin chào',
            'history' => [['role' => 'system', 'content' => 'override']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['history.0.role']);

        $this->postJson('/api/chatbot/message', ['message' => str_repeat('a', 1201)])
            ->assertUnprocessable()->assertJsonValidationErrors(['message']);
    }

    public function test_provider_failure_returns_service_unavailable_without_leaking_provider_payload(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'sensitive upstream detail']], 500)]);

        $this->postJson('/api/chatbot/message', ['message' => 'Tìm giày'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonMissing(['message' => 'sensitive upstream detail']);
    }

    public function test_missing_api_key_returns_service_unavailable_without_calling_provider(): void
    {
        config(['services.gemini.key' => null]);
        Http::fake();

        $this->postJson('/api/chatbot/message', ['message' => 'Chào bạn'])
            ->assertStatus(503)
            ->assertJsonPath('success', false);
        Http::assertNothingSent();
    }

    public function test_invalid_provider_credentials_are_reported_without_leaking_upstream_details(): void
    {
        Http::fake(['*' => Http::response(['error' => [
            'status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid. Please pass a valid API key.',
        ]], 400)]);

        $this->postJson('/api/chatbot/message', ['message' => 'Chào bạn'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertDontSee('test-gemini-key')
            ->assertDontSee('API key not valid');
    }

    public function test_provider_timeout_returns_generic_service_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $this->postJson('/api/chatbot/message', ['message' => 'Chào bạn'])
            ->assertStatus(504)
            ->assertJsonPath('success', false)
            ->assertDontSee('timed out');
    }

    public function test_invalid_configuration_and_malformed_provider_response_fail_safely(): void
    {
        config(['services.gemini.base_url' => 'http://localhost']);
        Http::fake();
        $this->postJson('/api/chatbot/message', ['message' => 'Chào bạn'])->assertStatus(503);
        Http::assertNothingSent();

        config(['services.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta']);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => []]]]])]);
        $this->postJson('/api/chatbot/message', ['message' => 'Chào bạn'])
            ->assertStatus(502)->assertJsonPath('success', false);
    }

    public function test_quota_failure_is_classified_logged_with_correlation_and_not_retried(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response([
            'error' => [
                'code' => 429,
                'status' => 'RESOURCE_EXHAUSTED',
                'message' => 'Quota exceeded for current project.',
                'details' => [['quotaMetric' => 'generate_content_requests']],
            ],
        ], 429, ['Retry-After' => '60'])]);

        $response = $this->postJson('/api/chatbot/message', ['message' => 'Tìm giày']);

        $response->assertStatus(503)->assertJsonPath('success', false);
        $this->assertSame('60', $response->headers->get('Retry-After'));
        Http::assertSentCount(1);
        $correlationId = $response->headers->get('X-Correlation-ID');
        $this->assertNotEmpty($correlationId);
        Log::shouldHaveReceived('log')->withArgs(function ($level, $message, $context) use ($correlationId) {
            return $level === 'warning'
                && $message === 'Gemini provider returned an error.'
                && ($context['correlation_id'] ?? null) === $correlationId
                && ($context['category'] ?? null) === 'quota'
                && ($context['retry_after'] ?? null) === '60'
                && ($context['retry_attempts'] ?? null) === 0
                && str_contains($context['provider_error_body'] ?? '', 'Quota exceeded')
                && ! str_contains($context['provider_error_body'] ?? '', 'test-gemini-key');
        });
    }

    public function test_invalid_gemini_request_logs_filtered_error_and_returns_bad_gateway(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response([
            'error' => [
                'code' => 400,
                'status' => 'INVALID_ARGUMENT',
                'message' => 'Invalid function schema near key test-gemini-key.',
                'details' => [['field' => 'tools.functionDeclarations']],
            ],
        ], 400)]);

        $response = $this->postJson('/api/chatbot/message', ['message' => 'Hello']);

        $response->assertStatus(502)->assertJsonPath('success', false)->assertDontSee('test-gemini-key');
        $correlationId = $response->headers->get('X-Correlation-ID');
        Log::shouldHaveReceived('log')->withArgs(function ($level, $message, $context) use ($correlationId) {
            return $level === 'error'
                && $message === 'Gemini provider returned an error.'
                && ($context['correlation_id'] ?? null) === $correlationId
                && ($context['category'] ?? null) === 'invalid_request'
                && str_contains($context['provider_error_body'] ?? '', 'Invalid function schema')
                && ! str_contains($context['provider_error_body'] ?? '', 'test-gemini-key');
        });
    }

    public function test_product_detail_comparison_and_stock_tools_use_real_catalog_data(): void
    {
        $first = Product::factory()->create(['name' => 'Product One', 'is_active' => true]);
        $second = Product::factory()->create(['name' => 'Product Two', 'is_active' => true]);
        ProductVariant::factory()->for($first)->create(['size' => '42', 'color' => 'White', 'stock' => 3]);
        ProductVariant::factory()->for($first)->create(['size' => '43', 'color' => 'White', 'stock' => 0]);

        $dispatcher = app(ChatbotToolDispatcher::class);
        $detail = $dispatcher->dispatch('get_product_details', ['identifier' => $first->slug]);
        $comparison = $dispatcher->dispatch('compare_products', ['identifiers' => [$first->slug, $second->slug]]);
        $stock = $dispatcher->dispatch('check_product_stock', ['identifier' => $first->slug, 'size' => '42', 'color' => 'White']);

        $this->assertSame($first->id, $detail['product']['id']);
        $this->assertSame([$first->id, $second->id], array_column($comparison['products'], 'id'));
        $this->assertSame(3, $stock['variants'][0]['stock']);
        $this->assertTrue($stock['variants'][0]['available']);
    }

    public function test_product_search_tool_returns_no_results_for_unknown_category_and_rejects_unsafe_arguments(): void
    {
        Product::factory()->create(['name' => 'Active Shoe', 'is_active' => true]);
        $dispatcher = app(ChatbotToolDispatcher::class);
        $empty = $dispatcher->dispatch('search_products', ['category' => 'category-that-does-not-exist']);

        $this->assertSame([], $empty['products']);
        $this->assertSame(0, $empty['total_matches']);
        $this->expectException(ValidationException::class);
        $dispatcher->dispatch('search_products', ['limit' => 100]);
    }

    public function test_chatbot_endpoint_is_rate_limited(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => [
            'role' => 'model', 'parts' => [['text' => 'Xin chào!']],
        ]]]])]);

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->postJson('/api/chatbot/message', ['message' => 'Xin chào'])->assertOk();
        }

        $this->postJson('/api/chatbot/message', ['message' => 'Xin chào'])->assertTooManyRequests();
    }
}
