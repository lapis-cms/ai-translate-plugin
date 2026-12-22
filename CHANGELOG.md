# Changelog

## 1.1.0 – 2026-12-22

- Added MCP tools (`translate_status`, `translate_page`) via `Lapis\Events\McpRegistering` with safe status reporting (never exposing API keys), read-only enforcement, draft-only page translation, and MCP user attribution. Requires `lapis/cms ^1.3`.

## 1.0.0 – 2026-12-22

Initial release: DeepL (free & Pro) and OpenAI-compatible LLM page translation into unpublished drafts, preserving HTML, links, and nested repeat/section structures; More → AI Translate editor panel; `./lapis translate:page` CLI command; audit log entries. English and Hungarian texts.
