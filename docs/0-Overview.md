Overview[(中文)](0-Overview-zh.md) | [Credentials →](1-Credentials.md)

---

## SDK Integration

When calling APIs, it is recommended to integrate the SDK in your project. Using the SDK simplifies development, speeds up integration, and reduces long-term maintenance costs. Volcengine SDK integration typically includes three steps: importing the SDK, configuring access credentials, and writing API call code.

## Requirements

1. PHP version **>= 5.5**.
2. It is recommended to use **Composer** for dependency management.

## Change Notes

- **Remove `getModelName()`**: The generated metadata method is removed. Use `get_class($model)` to get the PHP class name. Getters for actual `model_name` business fields remain available.
- **Fix `object` response deserialization**: Scalars and arrays retain their types; objects are still converted to associative arrays. Replace `getDefault()[0]` with `getDefault()` when unwrapping scalars. Keep `[0]` for actual list items.

## Table of Contents

1. [Credentials](1-Credentials.md) — AK/SK, STS, AssumeRole, OIDC, SAML, ECS Role, Default Chain
2. [Endpoint Configuration](2-Endpoint.md) — Custom Endpoint, RegionId, Automatic Resolution
3. [Transport](3-Transport.md) — HTTPS Scheme, SSL Verification, TLS Version
4. [Proxy](4-Proxy.md) — HTTP(S) Proxy Configuration
5. [Timeout](5-Timeout.md) — Request Timeout Configuration
6. [Retry](6-Retry.md) — Retry Strategy
7. [Error Handling](7-ErrorHandling.md) — Exception Handling
8. [Debugging](8-Debugging.md) — Debug Mode

---

English | [中文](0-Overview-zh.md)
