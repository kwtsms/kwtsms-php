<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/readme-header-dark.png">
  <img alt="kwtSMS for PHP: SMS and OTP through kwtSMS" src=".github/assets/readme-header-light.png">
</picture>

# kwtSMS PHP Client

[![Latest Version](https://img.shields.io/packagist/v/kwtsms/kwtsms.svg?style=flat-square)](https://packagist.org/packages/kwtsms/kwtsms)
[![Total Downloads](https://img.shields.io/packagist/dt/kwtsms/kwtsms.svg?style=flat-square)](https://packagist.org/packages/kwtsms/kwtsms)
[![PHP Version](https://img.shields.io/packagist/php-v/kwtsms/kwtsms.svg?style=flat-square)](https://packagist.org/packages/kwtsms/kwtsms)
[![License](https://img.shields.io/packagist/l/kwtsms/kwtsms.svg?style=flat-square)](LICENSE)
[![CI](https://img.shields.io/github/actions/workflow/status/kwtsms/kwtsms-php/ci.yml?branch=main&style=flat-square&label=CI)](https://github.com/kwtsms/kwtsms-php/actions/workflows/ci.yml)

kwtSMS API Client for PHP. Official library to interface with the Kuwait SMS gateway (kwtsms.com).

---

## About kwtSMS

kwtSMS is a Kuwait-based SMS gateway trusted by businesses to deliver messages worldwide, with private Sender IDs, free API testing, non-expiring credits, and competitive flat-rate pricing. Open a free account in under a minute, no paperwork required. [Get started](https://www.kwtsms.com/cportal/signup/?utm_source=php&utm_medium=readme&utm_campaign=integrations)

---

## Requirements

- PHP 7.4+
- `ext-curl`
- `ext-json`

---

## Installation

```bash
composer require kwtsms/kwtsms
```

If you don't have a project directory yet:

```bash
mkdir my-project && cd my-project
composer require kwtsms/kwtsms
```

---

## Quick Start

```php
require 'vendor/autoload.php';

use KwtSMS\KwtSMS;

$sms = KwtSMS::from_env();

$result = $sms->send('965XXXXXXXX', 'Your OTP for MYAPP is: 123456');

if ($result['result'] === 'OK') {
    echo "Sent! Cost: {$result['points-charged']} credits\n";
} else {
    echo "Error [{$result['code']}]: {$result['description']}. {$result['action']}\n";
}
```

---

## Configuration

### Environment variables / `.env` file (recommended)

Create a `.env` file in your project root (add it to `.gitignore`):

```ini
KWTSMS_USERNAME=php_username        # API user, NOT your phone number or website login
KWTSMS_PASSWORD=php_password
KWTSMS_SENDER_ID=KWT-SMS            # Replace with a private Sender ID before going live
KWTSMS_TEST_MODE=1                  # 1, true, yes or on (any case, spaces ignored) = test mode; any other value or unset = live
KWTSMS_LOG_FILE=                    # Optional request log (phone numbers, texts): full path OUTSIDE the web root. Empty = off.
```

Credentials are at: kwtsms.com → Account → API.

Load with:

```php
$sms = KwtSMS::from_env();
```

`from_env()` reads credentials in this order:
1. System environment variables (Docker, CI, server config)
2. `.env` file in the current working directory

`.env` parsing rules:
- Lines starting with `#` are skipped
- Quoted values (`"value"` or `'value'`) have quotes stripped
- Unquoted values: trailing inline comments (space + `#`) are stripped
- Embedded newlines in values are stripped (prevents env-injection)

### Constructor injection

```php
$sms = new KwtSMS(
    'php_username',
    'php_password',
    'MY-BRAND',           // sender ID
    false,                // test mode
    '/var/log/myapp/kwtsms.log'  // optional log file, outside the web root; default: no file
);
```

Credentials have embedded newlines stripped automatically. The `log_file` path is
rejected if it contains `..` (path traversal guard).

---

## Methods

### `verify()`

Test credentials and fetch current balance.

```php
[$ok, $balance, $error] = $sms->verify();

if ($ok) {
    echo "Connected! Balance: {$balance} credits\n";
} else {
    echo "Failed: {$error}\n";
}
```

**Returns:** `[bool $ok, float $balance, string $error]`

Always call `verify()` at startup to detect wrong credentials (ERR003),
blocked account (ERR005), or IP not whitelisted (ERR024).

---

### `balance()`

Fetch current credit balance.

```php
$balance = $sms->balance(); // float|null
```

**Returns:** `float` on success, `null` on failure. Always makes an API call.

---

### `purchased()`

Return the total credits purchased on the account, cached from the last `verify()` or `balance()` call.

```php
$purchased = $sms->purchased(); // float|null. Null until verify() or balance() has been called.
```

**Returns:** `float|null`

---

### `send()`

Send SMS to one or more recipients.

```php
// Single number
$result = $sms->send('965XXXXXXXX', 'Hello from kwtSMS!');

// Per-message sender ID override
$result = $sms->send('965XXXXXXXX', 'Hello!', 'MY-BRAND');

// Multiple numbers: array or comma-separated string
$result = $sms->send(['965XXXXXXXX', '96512345678'], 'Bulk announcement');
$result = $sms->send('965XXXXXXXX,96512345678', 'Bulk announcement');
```

**What `send()` does automatically:**

- Normalizes all phone numbers (strips `+`, `00`, spaces, dashes, converts Arabic/Hindi digits)
- Deduplicates: the same normalized number is only charged and dispatched once
- Cleans the message via `MessageUtils::clean_message()` (see below)
- Returns ERR009 locally (no API call, no credits consumed) if the message is empty or becomes empty after cleaning
- Splits >200 numbers into 200-number batches with 0.5s inter-batch delay
- Bulk sends (>200 numbers) retry ERR013 (queue full) automatically: 30s, 60s, 120s backoff, up to 4 attempts; a single send returns ERR013

**Success response (single / ≤200 numbers):**

```json
{
  "result": "OK",
  "msg-id": "f4c841adee210f31307633ceaebff2ec",
  "numbers": 1,
  "points-charged": 1,
  "balance-after": 180
}
```

**Success response (bulk / >200 numbers):**

```json
{
  "result": "OK",
  "batches": 3,
  "msg-ids": ["abc...", "def...", "ghi..."],
  "numbers": 550,
  "points-charged": 550,
  "balance-after": 450,
  "errors": []
}
```

**Error response:**

```json
{
  "result": "ERROR",
  "code": "ERR006",
  "description": "No valid phone numbers.",
  "action": "Make sure each number includes the country code (e.g. 965XXXXXXXX)."
}
```

**Unknown outcome and `clientRef`:**

- If a send may have reached kwtSMS but the answer was lost (timeout after connecting, connection reset, empty reply, non-JSON body, or a 5xx without a kwtSMS error code), the result is `code` `UNKNOWN_OUTCOME`. Check the Sending Queue or message reports in your account before you send again. It is never retried automatically. `ERR999` means the request never reached kwtSMS (DNS, connect or TLS failure).
- Optional fourth argument `$clientRef` (max 128 characters, up to 200 numbers per call, kept in this object only, never sent to the API): the same reference with the same numbers, message, sender ID and test flag after an OK or unknown result returns that result and sends nothing; while the first send is running it returns `SEND_IN_PROGRESS`. The same reference with other content returns `REFERENCE_REUSED` and sends nothing: use a new reference for each new message. A call with a reference and more than 200 numbers is refused and nothing is sent. An API error does not keep the reference. The last 1000 references are remembered; the oldest finished ones are dropped, never one whose send is still running.

```php
$result = $sms->send('965XXXXXXXX', 'Your code is 123456', null, 'order-1042-otp');
if (($result['code'] ?? '') === 'UNKNOWN_OUTCOME') {
    echo $result['action']; // check the account before you send again
}
```

**Time limit:** one API call takes at most 15 seconds. When a visitor waits for the page, set a shorter time: `$sms->setTimeout(5);`

Always save `msg-id` (needed for status/DLR lookups) and `balance-after`
(avoids an extra `/balance/` call).

Credit values (`points-charged`, `balance-after`, balance) use the exact decimal values when the API sends them.

---

### `validate()`

Validate and normalize a list of phone numbers locally. No API call is made.

```php
$report = $sms->validate(['abcd', '+965 XXXX XXXX', '96522334455']);

echo $report['nr'];  // total submitted: 3
echo $report['ok'];  // locally valid:   2
echo $report['er'];  // invalid:         1

foreach ($report['rejected'] as $r) {
    echo "{$r['number']}: {$r['error']}\n";
}

// Full per-number detail:
foreach ($report['raw'] as $entry) {
    // $entry['phone']      original input
    // $entry['valid']      bool
    // $entry['normalized'] normalized number (if valid)
    // $entry['error']      error message (if invalid)
}
```

For pre-campaign routing validation (checks if numbers are routable on your account),
use the kwtSMS web dashboard or call the API directly via `/API/validate/`.

---

### `senderids()`

List Sender IDs registered on the account.

```php
$result = $sms->senderids();
print_r($result['senderids']); // ['MY-APP', 'KWT-SMS']
```

---

### `coverage()`

List active country prefixes on the account.

```php
$result = $sms->coverage();
print_r($result['prefixes']);
```

---

### `status(string $msgId)`

Check the queue/dispatch status of a sent message. Use the `msg-id` returned by `send()`.

```php
$result = $sms->status($msgId);

if ($result['result'] === 'OK') {
    echo $result['status'];      // e.g. "sent"
    echo $result['description']; // e.g. "Message successfully sent to gateway"
} else {
    // ERR029: msg-id not found
    // ERR030: stuck in queue - delete at kwtsms.com → Queue to recover credits
    echo $result['action'];
}
```

---

### `dlr(string $msgId)`

Retrieve delivery reports for a sent message. Only available for international (non-Kuwait) numbers. Wait at least 5 minutes after sending before calling.

```php
$result = $sms->dlr($msgId);

if ($result['result'] === 'OK') {
    foreach ($result['report'] as $entry) {
        echo $entry['Number'] . ': ' . $entry['Status'] . "\n";
        // e.g. "965XXXXXXXX: Received by recipient"
    }
}
```

> Kuwait numbers do not support DLR. For Kuwait delivery confirmation, use `status()` instead.

---

## Utility Classes

### `PhoneUtils::validate_phone_input()`

Validate and normalize a single phone number string.

```php
use KwtSMS\PhoneUtils;

[$valid, $error, $normalized] = PhoneUtils::validate_phone_input('+٩٦٥ XXXX XXXX');
// $valid      true
// $error      null
// $normalized "965XXXXXXXX"
```

Validation steps (in order):

1. Empty check
2. Email detection (`@` present)
3. Arabic/Hindi digit conversion + non-digit stripping
4. Leading zero stripping
5. Local trunk digit `0` stripped when country code is matched (e.g. `966 055...` → `966 55...`)
6. Length check: 7-15 digits
7. Country-specific format check: local digit count and mobile starting digit (60+ countries via `PHONE_RULES`). Unknown country codes pass with length-only validation.

### `PhoneUtils::find_country_code()` / `PhoneUtils::validate_phone_format()`

Lower-level helpers used internally by `validate_phone_input()`. Useful if you need to inspect the country code or run format checks independently.

```php
$cc    = PhoneUtils::find_country_code('965XXXXXXXX'); // "965"
[$ok, $err] = PhoneUtils::validate_phone_format('965XXXXXXXX'); // [true, null]
[$ok, $err] = PhoneUtils::validate_phone_format('96510000000'); // [false, "Invalid Kuwait mobile number: ..."]
```

### `PhoneUtils::normalize_phone()`

Normalize without validating. Useful for bulk pre-processing.

```php
$normalized = PhoneUtils::normalize_phone('+965 XXXX-XXXX'); // "965XXXXXXXX"
```

### `MessageUtils::clean_message()`

Strip content that causes silent delivery failures. Called automatically by `send()`.

```php
use KwtSMS\MessageUtils;

$clean = MessageUtils::clean_message($rawTemplate);
```

What it strips and why:

| Step | What | Why |
|------|------|-----|
| 0 | Invalid UTF-8 byte sequences stripped | Prevents silent `json_encode` failure (ERR999) on malformed input |
| 1 | HTML tags | Prevents ERR027 |
| 2 | Arabic/Hindi digits converted to Latin | OTP codes render consistently on all handsets |
| 3 | Hidden Unicode (U+200B zero-width space, U+FEFF BOM, U+00AD soft hyphen, etc.) | Common in copy-pasted text from Word/PDFs; causes spam filter rejection |
| 4 | Emojis: standard, country flags (U+1F1E0-U+1F1FF), mahjong tiles (U+1F000), keycap combiner (U+20E3), tags block (U+E0000-E007F) | Messages with emojis queue indefinitely with no error returned |
| 5 | Other control characters | Prevents encoding issues |

Newlines (`\n`, `\r`), tabs (`\t`), Arabic text, and Latin punctuation are preserved.

---

## Phone Number Formats

The library normalizes all of these automatically:

| Input | Normalized |
|-------|-----------|
| `+965 XXXX XXXX` | `965XXXXXXXX` |
| `00965XXXXXXXX` | `965XXXXXXXX` |
| `(965) XXXX-XXXX` | `965XXXXXXXX` |
| `٩٦٥XXXXXXXX` (Arabic-Indic) | `965XXXXXXXX` |
| `۹۶۵XXXXXXXX` (Extended Arabic-Indic) | `965XXXXXXXX` |
| `966 055 123 4567` (Saudi with trunk 0) | `966551234567` |

Rejected inputs: email addresses, empty strings, fewer than 7 digits, more than 15 digits, numbers that don't match their country's digit length or mobile prefix rules.

---

## Error Handling

The library adds an `action` field to every error response:

```php
$result = $sms->send($phone, $message);

if ($result['result'] !== 'OK') {
    $code   = $result['code'];        // "ERR003"
    $desc   = $result['description']; // "Wrong API username or password."
    $action = $result['action'];      // "Check KWTSMS_USERNAME and KWTSMS_PASSWORD."
}
```

Numbers whose owners block SMS get nothing and cost nothing: an OK result lists them in `$result['blocked-numbers']`; when every number is blocked, the code is `ERR038`.

Never expose raw `ERR0XX` codes to end users.

| Situation | Error code | Recommended user message |
|-----------|-----------|--------------------------|
| Invalid phone number | ERR006, ERR025 | "Please enter a valid phone number." |
| Wrong credentials | ERR003 | "SMS service is temporarily unavailable." (log and alert admin) |
| No balance | ERR010, ERR011 | "SMS service is temporarily unavailable." (alert admin to top up) |
| Country not supported | ERR026 | "SMS delivery to this country is not available." |
| Rate limited | ERR028 | "Please wait before requesting another code." |
| Message rejected | ERR031, ERR032 | "Your message could not be sent. Please try again." |
| Queue full | ERR013 | Bulk sends retry automatically; a single send returns it, wait and send again |
| Outcome unknown | UNKNOWN_OUTCOME | "We could not confirm the message. Please check before you send again." |
| Network error | ERR999 | "Could not connect to SMS service. Please try again." |

---

## CLI

The CLI tool has moved to a dedicated package: **[kwtsms-cli](https://github.com/kwtsms/kwtsms-cli)**

---

## Logging

When `KWTSMS_LOG_FILE` is set, every API request is appended to the file as a
newline-delimited JSON (NDJSON) entry:

```json
{"ts":"2026-03-05T12:00:00Z","endpoint":"send","request":{...,"password":"***"},"response":{...},"ok":true,"error":null}
```

The password is always masked as `***`. Logging never throws; failures are silently
ignored so they cannot crash the main application flow.

### User-Agent

Every API request carries the User-Agent `kwtsms-php/<version>`: the library name and version only, no
personal or customer data. Pass your own product token as the sixth constructor argument to put it in front:

```php
$sms = new KwtSMS($user, $pass, 'MY-SENDER', false, '', 'my-shop/2.1.0');
// User-Agent: my-shop/2.1.0 kwtsms-php/1.8.0
```

---

## Sender ID

- `KWT-SMS` is a shared test sender. It causes delivery delays and is blocked on
  Virgin Kuwait. Never use it in production.
- **Transactional SenderID:** required for OTP. Bypasses DND (Do Not Disturb)
  filtering. Cost: 15 KD one-time. Processing: ~5 business days.
- **Promotional SenderID:** for bulk/marketing. Silently blocked on DND numbers
  (credits still charged). Cost: 10 KD one-time.
- SenderIDs are case-sensitive and cannot be transferred between providers.

---

## Security Checklist

```
BEFORE GOING LIVE:
[ ] Private Sender ID registered (not KWT-SMS)
[ ] Transactional Sender ID for OTP (not promotional)
[ ] Test mode OFF (KWTSMS_TEST_MODE=0)
[ ] CAPTCHA on all SMS-triggering forms
[ ] Rate limit per phone number (max 3-5 per hour)
[ ] Rate limit per IP address (max 10-20 per hour)
[ ] OTP codes stored as HMAC hash, not plaintext
[ ] Admin alert on low balance
[ ] .env in .gitignore; credentials never committed
```

---

## FAQ

**My message returned OK but the recipient didn't receive it. What happened?**

Check the Sending Queue at kwtsms.com. If it is stuck there, it was accepted but
not dispatched. Common causes: emoji in the message, hidden characters from
copy-pasting, spam filter trigger, or `KWTSMS_TEST_MODE=1` still set. Delete
stuck messages from the queue to recover credits.

**What is the difference between Test mode and Live mode?**

Test mode (`KWTSMS_TEST_MODE=1`) queues the message but never delivers it. Its
credits are held until you delete it from the Sending Queue in your kwtsms.com
account. Use this during development. Set to `0` before
going live.

**Why should I not use `KWT-SMS` as my Sender ID in production?**

`KWT-SMS` is a shared promotional sender. It causes delivery delays, is blocked
on Virgin Kuwait, and cannot bypass DND filtering. Register a private
Transactional Sender ID for OTP flows.

**I'm getting ERR003. What's wrong?**

You are using the wrong credentials. The API requires your API username and
password, not your account phone number or website login. Find them at
kwtsms.com → Account → API.

**Can I send to international numbers?**

Yes, to about 200 countries. On new accounts international sending is off. Ask kwtSMS support to open the countries you need. International sending has a daily limit; over it, the API returns ERR035. The countries and prices are on https://www.kwtsms.com/coverage/.

Rules in short:
- Transactional messages only (OTP, payment links). No bulk or promotional messages.
- The Sender ID abroad is KWT-SMS. You can register your own Sender ID in a country only if you hold an active business license in that country (same name as in Kuwait).
- Many networks abroad filter messages with links, and the credits are still deducted.
- International traffic has limits (share of your traffic, warnings and a daily maximum). International coverage also raises your exposure to bot abuse, so protect your OTP and sign-up forms (CAPTCHA, rate limits).

Current rules, limits and credits per country: https://www.kwtsms.com/faq/send-international-sms-messages.html

**Why does my message show "KWT-SMS" as the sender abroad?**

Outside Kuwait, messages are sent with the Sender ID KWT-SMS. Your own Sender ID works in another country only if you hold an active business licence in that country (same name as in Kuwait). Inside Kuwait, your own Sender ID shows as usual.

<div dir="rtl">

**لماذا يظهر اسم المرسل "KWT-SMS" عند الإرسال إلى خارج الكويت؟**

خارج الكويت تُرسل الرسائل باسم المرسل KWT-SMS. لا يعمل اسم المرسل الخاص بكم في دولة أخرى إلا إذا كان لديكم ترخيص تجاري ساري في تلك الدولة (بنفس الاسم المستخدم في الكويت). داخل الكويت يظهر اسم المرسل الخاص بكم كالمعتاد.

</div>

---

## Examples

See `examples/` for runnable code covering every use case:

| # | File | What it covers |
|---|------|----------------|
| 01 | `01-quickstart.php` | Verify credentials, send first SMS |
| 02 | `02-otp.php` | Basic OTP flow |
| 03 | `03-bulk.php` | Bulk send, auto-batching |
| 04 | `04-validation.php` | Phone number validation |
| 05 | `05-error-handling.php` | Error categories and retry logic |
| 06 | `06-message-cleaning.php` | Message cleaning internals |
| 07 | `07-laravel.php` | Laravel Service Provider and Notification channel |
| 08 | `08-wordpress.php` | WordPress plugin, WooCommerce, 2FA login |
| 09 | `09-otp-production.php` | Production OTP: DB, CAPTCHA, rate limiting, brute-force protection |

Full documentation for each example is in `examples/docs/`.

---

## Help & Support

- **[kwtSMS FAQ](https://www.kwtsms.com/faq/)**: credits, sender IDs, OTP, delivery
- **[kwtSMS Support](https://www.kwtsms.com/support.html)**: tickets and help articles
- **[API Documentation (PDF)](https://www.kwtsms.com/doc/KwtSMS.com_API_Documentation_v41.pdf)**: REST API v4.1 reference
- **[kwtSMS Dashboard](https://www.kwtsms.com/login/)**: recharge, sender IDs, logs
- **[Other Integrations](https://www.kwtsms.com/integrations.html)**: plugins for other platforms

---

## License

MIT
