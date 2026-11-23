# NOX-DEFENSE — Final Layered Architecture for GET/POST `/api/v1/configs`

This is the build spec. It fuses the four designs: NoxEnvelope's double-DH envelope (the only one with **no decryptable secret in the APK** — this kills the fatal flaw in the transport lens's `crypto_box_seal` static key), the attestation lens's **hardware-bound ECDSA enrollment** (Play Integrity off the hot path), the transport lens's **SPKI pinning + Ed25519 signed rotation**, and the pragmatic lens's **damage-bounding** (per-device subset + watermarking). Every red-team gap is closed except the one that is mathematically unclosable (attacker #4), which is explicitly bounded rather than pretended away.

---

## 1. The five layers (exact primitives + libraries)

| Layer | Purpose | Laravel (PHP 8.3) | Flutter (pub.dev) |
|---|---|---|---|
| **L1 Transport** | Kill passive sniffer + CA-MITM | nginx TLS 1.3 only, operator-managed leaf (ECDSA P-256), key reused across renewals; `ssl_ecdh_curve X25519:prime256v1` | `dio` 5.x + `IOHttpClientAdapter.validateCertificate` doing **SPKI SHA-256 pin** (not `badCertificateCallback`); `basic_utils` for SPKI extraction; also ship `network_security_config.xml` `<pin-set>` |
| **L2 Envelope** | Payload confidentiality **independent of TLS** + forward secrecy | `ext-sodium`: `sodium_crypto_scalarmult`, `sodium_crypto_generichash` (BLAKE2b KDF), `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt` | `sodium_libs` ^3.x (**Sumo init required** for `scalarMult`) — interop-exact with ext-sodium |
| **L3 Attestation + client identity** | Kill scrapers/fake clients; bind to genuine app on genuine device | `google/apiclient` (`decodeIntegrityToken`) OR local decode via `web-token/jwt-framework`; `ext-openssl` for Android Key Attestation X.509 chain verify | `play_integrity_flutter` (or MethodChannel to `StandardIntegrityManager`); Kotlin platform channel for **StrongBox ECDSA P-256** keygen with `setAttestationChallenge` |
| **L4 Anti-replay + rate/anomaly** | Stop replay, token farming, bulk harvest | Redis: single-use nonce (`SET NX EX`), challenge store, `RateLimiter` keyed on **attested device hash**, keybox-reuse clustering | timestamp (unix ms) + 128-bit nonce per request; ECDSA-sign the canonical string |
| **L5 Damage-bounding + rotation + obfuscation** | Make a #4 leak small, traceable, decaying | Filament CRUD: per-device **config subset**, per-config watermark/UUID, `is_active` rotation, Ed25519-signed key manifest (root key offline) | `flutter build --obfuscate --split-debug-info`; `freerasp` (soft signal → server risk score); secrets assembled at runtime, never plain string literals |

**Decisive choices that resolve the red-team contradictions:**
- **Drop HMAC entirely.** Enrollment mints a **non-exportable ECDSA P-256 key in StrongBox/TEE** — there is no secret at rest to lift from memory (closes attestation-lens win "C").
- **Use the double-DH envelope, NOT `crypto_box_seal`.** The APK ships **only public keys** (server static X25519 pub + Ed25519 root pub + server Ed25519 response-verify pub). The client's X25519 is **ephemeral per launch**. This closes the transport-lens fatal flaw (static shared decryption key = one extraction breaks everyone forever). Here, extracting one device yields at most that one session.
- **Never return the full pool.** Serve a deterministic 2–3 config **subset** per attested device (closes the "one request = whole asset" flaw in lenses 3 and 4).

---

## 2. Wire protocol

Two endpoints. **`POST /api/v1/enroll`** runs once per install (Play Integrity on this path only). **`POST /api/v1/configs`** runs every launch (hot path, no Google call).

### 2a. Enrollment (once per install)

```
GET  /api/v1/enroll/challenge      -> { "challenge": b64url(32B) }   // Redis TTL 300s, single-use
```
Client then:
1. Generates **non-exportable ECDSA P-256 key** in AndroidKeyStore, `setIsStrongBoxBacked(true)`, `setAttestationChallenge(challenge)`.
2. Requests Play Integrity token with `requestHash = challenge`.
3. Exports the key-attestation X.509 chain + device signing pubkey.

```
POST /api/v1/enroll
  { "integrity_token": "...", "sign_pub": b64(P256 pub), "attest_chain": [b64 der,...] }
Server verifies (ALL must pass, else 403):
  - Integrity: requestHash==challenge (hash_equals, then Redis::del), requestPackageName==expected,
    certificateSha256Digest ∈ expected, appRecognitionVerdict==PLAY_RECOGNIZED,
    deviceRecognitionVerdict CONTAINS MEETS_STRONG_INTEGRITY, token timestampMillis fresh (<5min)
  - Key attestation: chain -> pinned Google hardware root; KeyDescription ext (OID 1.3.6.1.4.1.11129.2.1.17)
    attestationChallenge==challenge, securityLevel∈{TrustedEnvironment,StrongBox}, origin=GENERATED, exportable=false
  - Keybox-reuse check: reject if this attestation root/keybox already bound to many device_ids
Response: { "device_id": uuid, "verified_until": unix, "server_pubkey_id": "k1" }
```
Client stores `device_id` in `flutter_secure_storage`. **No secret is returned or stored** — the signing key lives only in the TEE.

### 2b. Config fetch (every launch — hot path)

**Request body (JSON over pinned TLS):**
```json
{ "v":1, "key_id":"AAAAAQ==", "device_id":"<uuid>",
  "ec": "b64(32B ephemeral X25519 pub, fresh per launch)",
  "ts": 1751990400123, "nonce":"b64(16B)" }
```
**Headers:** `X-Device-Id`, `X-Sig: b64(ECDSA-P256-SHA256( "POST\n/api/v1/configs\n{ts}\n{nonce}\n{sha256hex(body)}" ))` — signed by the TEE key.

**Server pipeline (fail-closed at every step):**
1. Resolve `device_id`; reject if `status=revoked` or `now > verified_until` (→ `401 needs_reattest`).
2. `|now − ts| ≤ 60s`; `Redis::set("nonce:$device:$nonce",1,'EX',120,'NX')` — null ⇒ `409 replay`.
3. `openssl_verify(string_to_sign, sig, device_sign_pub, OPENSSL_ALGO_SHA256)` ⇒ `403 bad_signature`.
4. `RateLimiter` on `device_id` (e.g. 6/min, 60/day) + velocity anomaly (device pulling across many `rotation_id`s → flag).
5. **Compute the double-DH envelope** (below) over the **per-device subset**.

**Response — binary envelope (`application/octet-stream`), or base64 fields in JSON:**
```
byte  0      : version = 0x01
bytes 1..4   : key_id (4B BE, which server static X25519 key)
bytes 5..36  : es_pub  (32B server ephemeral X25519 pub)
bytes 37..60 : nonce   (24B XChaCha20-Poly1305-IETF)
bytes 61..   : ciphertext || 16B Poly1305 tag
```
- `dh_ee = scalarmult(es_priv, ec)` ; `dh_es = scalarmult(S_priv, ec)`
- `k = BLAKE2b-256("noxvpn/v1/kdf" || dh_ee || dh_es || ec || es_pub || S_pub || key_id)`
- `AAD = version(1) || key_id(4) || ec(32) || es_pub(32)`
- `ct = xchacha20poly1305_ietf_encrypt(subset_json, AAD, nonce, k)`
- Server then `sodium_memzero`s `es_priv, dh_ee, dh_es, k, S_priv`. **Stateless.**

**Decrypted plaintext (client-only, never to disk):**
```json
{ "rotation_id":4417, "issued_at":..., "ttl":600,
  "configs":["vless://<per-device-UUID>@...","vmess://...","trojan://..."],
  "wm":"<per-device watermark>" }
```
Client recomputes `dh_ee=scalarmult(ec_priv,es_pub)`, `dh_es=scalarmult(ec_priv,S_pub)`, derives `k`, opens AEAD. **Tag failure ⇒ abort hard, do not retry.** Wipes `ec_priv`.

Why the envelope survives total TLS strip: `dh_es` proves the peer holds `S_priv` (server auth via pinned `S_pub`); a MITM without `S_priv` cannot derive `k`; any tamper fails Poly1305. `dh_ee` gives forward secrecy (both ephemerals wiped). AAD blocks downgrade/splicing.

---

## 3. Threat-coverage table (brutally honest)

| Attacker | Verdict | Why |
|---|---|---|
| **#1 Passive sniffer** | **FULLY DEFEATED** (belt + suspenders) | TLS 1.3 AEAD on the wire; even with TLS peeled the body is XChaCha20-Poly1305 under a per-launch double-DH key. Wire carries only public X25519 points + ciphertext. No offline attack. |
| **#2 Active MITM + user root CA** | **FULLY DEFEATED** | Android 7+ ignores user CAs; SPKI pinning (fail-closed) tears the socket before any byte leaves. **Even if pinning is stripped**, the envelope's `dh_es` authenticates the server via the APK-pinned `S_pub` — attacker without `S_priv` is a blind ciphertext relay. Tamper fails the tag. |
| **#3 Scraper (curl/python/repackaged APK)** | **FULLY DEFEATED at scale** | Cannot mint a StrongBox-attested enrollment: no valid Play Integrity token (fails `PLAY_RECOGNIZED` + cert digest + `MEETS_STRONG_INTEGRITY`), no hardware key attestation. Without enrollment there is no ECDSA key ⇒ every `/configs` call is `403 bad_signature`. **Distributed genuine-device farm is MITIGATED not defeated** — throttled by per-device rate limit + keybox-reuse clustering + subset-only responses. |
| **#4 Frida on rooted device** | **MITIGATED ONLY — NOT defeatable** | The app must decrypt to use configs, so a runtime hook on `crypto_aead_xchacha20poly1305_ietf_decrypt` (or the parser) reads plaintext from RAM. Crypto contributes zero here. See §4. |

`MEETS_STRONG_INTEGRITY` genuinely blocks most rooted devices, but leaked/unrevoked hardware keyboxes (Magisk + PlayIntegrityFix + TrickyStore) can spoof it. That is why #4 is **bounded**, not claimed defeated.

---

## 4. Residual risk (#4) and how the design bounds the damage

**The unclosable truth:** once bytes reach an authorized client, that client can read them. A determined RE on a rooted device with an unrevoked keybox will enroll legitimately, hook the AEAD-open boundary, and harvest whatever that device is served. No client-side scheme changes this.

**What we changed so the leak is small, traceable, and decaying** (this is the real value-add over all four originals, each of which returned the whole pool):

1. **Per-device subset, not the full catalog.** Each device gets 2–3 configs deterministically derived from `HMAC(server_secret, device_id ‖ rotation_id)`. One hooked device leaks its slice, not the asset. Reconstructing the full pool now requires a **farm of distinct STRONG-passing devices**, each attributable.
2. **Per-config watermarking.** Every issued `vless://`/`vmess://` carries a device-unique UUID/credential. A leaked config maps back to a `device_id` → targeted revoke. Resale (one credential on thousands of IPs) is detectable server-side. Seed **canary configs** that flag harvesters on first use.
3. **Keybox/attestation-reuse detection + velocity analytics.** Cluster on attestation fields; ban keyboxes seen across many installs; flag devices pulling across many `rotation_id`s (farm signature). This is what actually catches the keybox-spoofed #4 that STRONG alone waves through.
4. **Fast rotation + short TTL (300–900s).** Flip `is_active` in Filament; a bumped `rotation_id` invalidates Redis; the fleet converges within one TTL. A harvested slice **rots quickly**, collapsing resale value.
5. **No forever-secret to extract.** Because there is no static decryption key in the APK (double-DH, ephemeral client key), a single extraction never yields "decrypt everything for everyone" — the transport-lens catastrophe is structurally impossible here.

**Net:** #4 exfiltrates a rotating, watermarked, per-device fraction at throttled velocity, under attribution. That is the mathematical ceiling; we hit it.

---

## 5. Phased build order (max protection-per-effort)

**Phase 0 — Pure Laravel, buildable NOW (no Flutter needed):**
- Config + KeyRing Filament resources; `server_keys(key_id, s_pub, s_priv_enc, status, retire_after)`; `devices(device_id, sign_pub, status, verified_until, attest_fingerprint)`.
- `S_priv` encrypted at rest (`Crypt::encryptString` / mounted secret), `sodium_memzero` after use.
- **L2 envelope endpoint** implemented and unit-tested with a **PHP test harness that plays the client** (generate ephemeral X25519 in PHP, do both DHs, open AEAD). This proves the whole crypto core with zero Flutter.
- Redis nonce/replay + `RateLimiter` + timestamp window.
- Ed25519 response-signing keypair + Ed25519 **root** keypair (root private key generated **offline**, kept offline). Signed pin/key manifest generator (CLI tool, not on web box).

**Phase 1 — Transport (Laravel + minimal Flutter):**
- nginx TLS 1.3, operator leaf, compute SPKI pins (`openssl x509 ... | openssl dgst -sha256 -binary | base64`).
- Flutter `dio` + `validateCertificate` SPKI pinning + `network_security_config.xml`. Integration test: unknown SPKI must be rejected on **every** Dio client/redirect.

**Phase 2 — Envelope client (needs Flutter):**
- `sodium_libs` Sumo init; port the Phase-0 PHP harness to Dart; end-to-end decrypt over pinned TLS. **At this point #1 and #2 are fully defeated.**

**Phase 3 — Attestation + identity (needs Flutter + Play Console):**
- Kotlin platform channel: StrongBox ECDSA keygen + attestation. `/enroll` + key-attestation chain verify + Play Integrity `decodeIntegrityToken`. Per-request ECDSA signing. **This is what defeats #3** — highest anti-scraper ROI, do not ship to production before this.

**Phase 4 — Damage-bounding + rotation + obfuscation:**
- Per-device subset derivation, per-config watermark/UUID injection, canary configs, keybox-reuse clustering, velocity anomaly + auto-revoke. `--obfuscate --split-debug-info`, `freerasp` soft signal, monotonic manifest version (anti-rollback).

> Ship gate: **Phase 0–2 = confidentiality (#1/#2)**. **Phase 3 = anti-scrape (#3), mandatory before public launch.** **Phase 4 = bounds #4**, iterate continuously.

---

## 6. Exact package lists

**Laravel (`composer`):**
- `google/apiclient` (or `google/auth`) — Play Integrity `decodeIntegrityToken` (or `web-token/jwt-framework` + `firebase/php-jwt` for local decode, no Google round-trip).
- `ext-sodium` (X25519 scalarmult, BLAKE2b, XChaCha20-Poly1305, Ed25519), `ext-openssl` (ECDSA attestation-chain verify), `ext-redis` / `predis/predis`.
- `filament/filament` (admin panel — already in project).
- No third-party crypto library; all crypto is native ext-sodium/openssl (constant-time, audited).

**Flutter (`pubspec.yaml`):**
- `sodium_libs` ^3.x (+ transitively `sodium`) — double-DH + AEAD, interop-exact with ext-sodium.
- `dio` ^5.x + `basic_utils` — SPKI pinning.
- `crypto` — SHA-256 body hash / nonce binding.
- `play_integrity_flutter` (or native `StandardIntegrityManager` via MethodChannel).
- `flutter_secure_storage` — `device_id` only (Keystore-wrapped).
- `freerasp` — root/Frida/emulator soft signal → server risk score.
- Custom Kotlin platform channel (no pub package exposes non-exportable StrongBox signing keys): `KeyPairGenerator("EC","AndroidKeyStore")`, `setIsStrongBoxBacked(true)`, `setAttestationChallenge(...)`, `Signature("SHA256withECDSA")`.

---

## Key-management summary (what ships in the APK)
**Public/verify-only, all of it:** server static X25519 pub(s) (current+next, 4-byte `key_id`), Ed25519 **root** pub (signs the rotation manifest), Ed25519 response-verify pub, SPKI pins (live+backup), package/Play config. **Zero decryptable secret, zero signing secret** in the binary. Rotation: config = flip `is_active` (instant, next launch); server static X25519 = manifest signed by offline Ed25519 root, `status: next→active→retired` with 7-day overlap and **monotonic version** (anti-rollback); device credential = per-device revoke (instant 403) or global key-epoch bump forcing re-enroll. Only changing the Ed25519 root pub needs an app release.