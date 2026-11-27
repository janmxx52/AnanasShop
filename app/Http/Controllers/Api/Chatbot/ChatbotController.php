<?php

namespace App\Http\Controllers\Api\Chatbot;

use App\Http\Controllers\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChatbotMessageRequest;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\GeminiProviderException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class ChatbotController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly ChatbotService $chatbot) {}

    public function message(ChatbotMessageRequest $request)
    {
        $correlationId = (string) Str::uuid();
        Log::info('Chatbot request received.', [
            'correlation_id' => $correlationId,
            'stage' => 'request_received',
            'config_cached' => app()->configurationIsCached(),
        ]);

        try {
            $reply = $this->chatbot->reply(
                $request->validated('message'),
                $request->validated('history', []),
                $correlationId,
            );

            Log::info('Chatbot request completed.', [
                'correlation_id' => $correlationId,
                'stage' => 'request_completed',
                'product_count' => count($reply['products'] ?? []),
            ]);

            return $this->success($reply, 'Đã nhận phản hồi từ trợ lý mua sắm.')
                ->header('X-Correlation-ID', $correlationId);
        } catch (GeminiProviderException $exception) {
            Log::warning('Chatbot provider failure.', [
                'correlation_id' => $correlationId,
                'stage' => 'request_failed',
                'category' => $exception->category,
                ...$exception->context,
            ]);

            $message = match ($exception->httpStatus) {
                502 => 'Dịch vụ trợ lý nhận được phản hồi không hợp lệ. Vui lòng thử lại sau.',
                504 => 'Dịch vụ trợ lý phản hồi quá thời gian chờ. Vui lòng thử lại sau.',
                default => 'Trợ lý đang tạm thời không thể phản hồi. Vui lòng thử lại sau.',
            };

            $response = $this->error($message, null, $exception->httpStatus)
                ->header('X-Correlation-ID', $correlationId);
            $retryAfter = $exception->context['retry_after'] ?? null;
            if (in_array($exception->category, ['quota', 'rate_limited'], true)
                && is_string($retryAfter)
                && preg_match('/^\d{1,6}$/', $retryAfter)) {
                $response->header('Retry-After', $retryAfter);
            }

            return $response;
        } catch (RuntimeException $exception) {
            Log::error('Chatbot internal pipeline failed.', [
                'correlation_id' => $correlationId,
                'stage' => 'request_failed',
                'exception' => $exception::class,
                'exception_message' => $this->safeLogText($exception->getMessage()),
                'stack_trace' => $this->safeLogText($exception->getTraceAsString(), 6000),
            ]);

            return $this->error(
                'Đã xảy ra lỗi nội bộ. Vui lòng thử lại sau.',
                null,
                500
            )->header('X-Correlation-ID', $correlationId);
        } catch (\Throwable $exception) {
            Log::error('Unexpected chatbot failure.', [
                'correlation_id' => $correlationId,
                'stage' => 'request_failed',
                'exception' => $exception::class,
            ]);

            return $this->error('Đã xảy ra lỗi. Vui lòng thử lại sau.', null, 500)
                ->header('X-Correlation-ID', $correlationId);
        }
    }

    private function safeLogText(string $value, int $limit = 255): string
    {
        $value = preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[REDACTED_EMAIL]', $value) ?? $value;
        $value = preg_replace('/\b(?:\+?84|0)\d{8,10}\b/', '[REDACTED_PHONE]', $value) ?? $value;
        $value = preg_replace('/\bAIza[0-9A-Za-z_-]{20,}\b/', '[REDACTED_KEY]', $value) ?? $value;
        $value = preg_replace('/\bAQ\.[A-Za-z0-9_-]{20,}\b/', '[REDACTED_KEY]', $value) ?? $value;
        $value = preg_replace('/(?i)(api[_ -]?key|authorization|bearer|token|secret|password)(["\'\s:=]+)[^,"\'\s}]+/', '$1$2[REDACTED]', $value) ?? $value;

        return mb_substr($value, 0, $limit);
    }
}
