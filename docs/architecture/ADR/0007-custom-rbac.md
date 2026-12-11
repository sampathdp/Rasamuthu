# ADR-0007: Custom role/permission tables instead of a package

Status: Accepted

**Decision.** `roles`, `permissions`, `permission_role` and `role_user` are owned by the AccessControl module. Permission codes are declared in `PermissionRegistry` and synchronised by a seeder. `Gate::before` resolves any dotted ability (`can:sales.invoices.post`) against the user's cached permission set. `super_administrator` bypasses all checks, and inactive users are denied everything.

**Why.** No extra dependency (adding packages needs approval). Audited role changes and a registry-driven test can assert that every route declares an existing permission. The cache is invalidated through a version key whenever roles change.
