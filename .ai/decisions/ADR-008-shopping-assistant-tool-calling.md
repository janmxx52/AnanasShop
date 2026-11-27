# ADR-008: Shopping Assistant Tool Calling

> Date: 2026-11-27  
> Status: Accepted

## Context

The storefront needs natural language product discovery and customer support while keeping product queries and business facts under backend control.

## Decisions

- Expose a public `POST /api/chatbot/message` endpoint with an eight requests per minute throttle and bounded request/history sizes.
- Call Google Gemini from Laravel only through the existing `GeminiService`. API credentials and model configuration are server-side (`GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_BASE_URL`, `GEMINI_TIMEOUT`).
- Allow only predefined, validated product search, product detail, comparison, stock, and store information tools. Product search reuses `ProductRepository`; product payloads are transformed through `ProductResource`.
- Keep recent conversation text in browser memory and send a small validated history with each request. Do not persist chat transcripts in the database.
- Provide store information only from centralized facts verified in checkout and storefront code. Unverified policies must be disclosed as unavailable.
- Return structured product data separately from assistant text for storefront rendering.

## Consequences

- No database migration is required. Conversation history is lost when the page is refreshed or the widget is cleared.
- Deployments must set a server-side Gemini API key and may configure the model and timeout.
- Provider failures return a generic service error; provider payloads and secrets are not returned to clients.
