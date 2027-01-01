# Changelog

All notable changes to `kwtsms/kwtsms-php` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
This project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [Unreleased]

### Changed
- A Kuwait number without 965 gets a clear message: add 965 in front.

## [1.12.0] 2027-01-01

### Changed
- One API call takes up to 500 numbers, before 200. A longer list is split into groups of 500.
- The list of error codes matches the API documentation: ERR005 and ERR034 are gone.

### Fixed
- Bug fixes.
## [1.11.0] 2026-12-30

### Changed
- The same `$clientRef` with other numbers, message, sender ID or test flag now returns `REFERENCE_REUSED` and sends nothing. Before, it returned the first result and the new message was not sent.
- A send to more than 200 numbers with a `$clientRef` returns an error and sends nothing. Before, the reference was ignored.
- A send to more than 200 numbers where no batch was accepted and at least one has no answer now returns `UNKNOWN_OUTCOME` as its code.
- A send answered with a kwtSMS error code and HTTP 5xx now returns that code, not `UNKNOWN_OUTCOME`, and the `$clientRef` can be used again.
- The 0 after the country code (966 0559...) is now removed. Countries that keep it, such as Ivory Coast, stay as they are.
- Message cleaning keeps text such as "1 < 2", and phone numbers with digits other than 0-9, Arabic or Persian are refused.

### Fixed
- Bug fixes.

## [1.10.0] 2026-12-28

### Added
- `setTimeout()` sets the longest time for one API call. The default stays 15 seconds.

### Fixed
- Bug fixes.

## [1.9.1] 2026-12-23

### Changed
- The client writes a log file only when you give it a path. If you want a log, use a full path outside the web root. Delete any `kwtsms.log` that an older version left in your site folders.

## [1.9.0] 2026-12-20

### Added
- Unknown outcome: a send that may have reached kwtSMS without an answer returns UNKNOWN_OUTCOME and is never retried automatically.
- Optional client_ref: a repeated send with the same reference is not sent twice.
- Error codes ERR034, ERR035, ERR036, ERR037 (HTTPS required).

### Changed
- Credit values use the exact decimal values when the API sends them.
- KWTSMS_TEST_MODE accepts 1, true, yes or on, in any case, like the other kwtSMS libraries.

### Fixed
- Bug fixes.

---

## [1.8.1] 2026-11-06

### Changed

- Smaller Packagist download: library files only.

---

## [1.8.0] 2026-11-05

### Added
- Client identifies itself with its name and version; optional `$app_name` constructor argument.

### Changed
- Package author and license holder are now kwtSMS.
- Bug fixes.

---

## [1.7.0] 2026-03-18

### Changed
- Packagist package renamed from `kwtsms/kwtsms` to `kwtsms/kwtsms-php`. Update your `composer.json`; the PHP namespace (`KwtSMS\`) is unchanged.

---

## [1.6.0] 2026-03-17

### Added
- Early credential check in `send()`.

### Changed
- Bug fixes.

---

## [1.5.0] 2026-03-13

### Changed
- Bug fixes.

---

## [1.4.0] 2026-03-13

### Removed
- `bin/kwtsms` CLI tool, now [kwtsms-cli](https://github.com/kwtsms/kwtsms-cli). Remove the `"bin"` entry from `composer.json`.

---

## [1.3.0] 2026-03-13

### Added
- Country-specific phone validation (60+ countries).
- Trunk prefix handling.

---

## [1.2.0] 2026-03-05

### Added
- `status()` and `dlr()` methods.
- CI, security policy and README badges.

---

## [1.1.0] 2026-03-05

### Added
- Production OTP example and per-example guides.

### Changed
- Wider emoji cleaning.
- Messages with no usable text are caught before any API call.
- Maintenance.

---

## [1.0.0] 2026-03-05

### Added
- Initial release.
- Full API coverage: send, verify, balance, validate, sender IDs, coverage.
- Credentials from environment or `.env` file.
- Phone normalization, deduplication and message cleaning.
- Auto-batching for bulk sends and retry when the queue is full.
- All kwtSMS error codes mapped to action messages.
- Request logging with password masking.
- PHP 7.4+, no external dependencies.
- Test suite, examples and MIT License.

---

## Version History

| Version | Date | PHP | Notable Change |
|---------|------|-----|----------------|
| 1.7.0 | 2026-03-18 | 7.4+ | Packagist rename: kwtsms/kwtsms to kwtsms/kwtsms-php |
| 1.6.0 | 2026-03-17 | 7.4+ | Early credential check in send() |
| 1.5.0 | 2026-03-13 | 7.4+ | Bug fixes. |
| 1.4.0 | 2026-03-13 | 7.4+ | CLI tool moved to kwtsms-cli |
| 1.3.0 | 2026-03-13 | 7.4+ | Country-specific phone validation (60+ countries), trunk-zero stripping |
| 1.2.0 | 2026-03-05 | 7.4+ | status(), dlr(), CI, badges, SECURITY.md |
| 1.1.0 | 2026-03-05 | 7.4+ | Production OTP example, extended emoji ranges |
| 1.0.0 | 2026-03-05 | 7.4+ | Initial release |

---

[Unreleased]: https://github.com/kwtsms/kwtsms-php/compare/v1.7.0...HEAD
[1.7.0]: https://github.com/kwtsms/kwtsms-php/compare/v1.6.0...v1.7.0
[1.6.0]: https://github.com/kwtsms/kwtsms-php/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/kwtsms/kwtsms-php/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/kwtsms/kwtsms-php/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/kwtsms/kwtsms-php/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/kwtsms/kwtsms-php/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/kwtsms/kwtsms-php/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/kwtsms/kwtsms-php/releases/tag/v1.0.0
