# ADR-0008: Sanctum bearer tokens

Status: Accepted

**Decision.** Clients sign in at `POST /api/v1/auth/login` and receive an opaque bearer token. Tokens expire (`SANCTUM_TOKEN_EXPIRATION`, default 10080 minutes) and are stored hashed. A token can be linked to an approved mobile device. Blocking a device deletes its tokens, and changing a password revokes all other tokens. The API does not use stateful cookie authentication.
