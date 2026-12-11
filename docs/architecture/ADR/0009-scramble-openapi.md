# ADR-0009: OpenAPI generated with Scramble

Status: Accepted

**Decision.** `dedoc/scramble` infers the OpenAPI 3.1 document from routes, FormRequests and Resources. It is served at `/docs/api` (non-production) and exported to `docs/api/openapi.json`. Hand-written specs drift; inference keeps the contract aligned with the code.
