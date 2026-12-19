# Polyglot Codec Round-Trip Contract

This document is the language-neutral contract for which payload values
round-trip cleanly across SDKs and which require an explicit codec adapter
at the call site. The Go mappings below are part of the first-party Go SDK
contract. The [Go v1.0.0 qualification](https://github.com/durable-workflow/sdk-go/issues/245)
records live interoperability with the other SDKs. The TypeScript column is the
mapping the approved TypeScript prototype (`@durable-workflow/sdk`,
[tracking issue](https://github.com/durable-workflow/.github/issues/763)) must
implement. No TypeScript package is published yet, so the column is a contract
for that SDK, not a record of shipped behaviour.
This contract sits downstream of the SDK
neutrality contract (`docs/architecture/sdk-neutrality.md`) and the
codec-name advertisement rule (`codec_neutrality`), and is enforced by
the platform conformance suite.

The `payload_codec` envelope tag on every wire payload identifies the
codec used to encode the blob. The language-neutral v2 surface advertises
one universal codec:

| Codec | Use |
| --- | --- |
| `avro` | Required for every v2 workflow payload. The blob is a base64-encoded Avro single-object frame containing the fixed recursive `durable_workflow.protocol.Value` schema. JSON remains the HTTP document transport, not a payload codec. |

Legacy PHP v1 history can still name PHP-engine-specific serializers only at
the internal import/drain boundary. They are not v2 SDK choices and are not
advertised as engine-specific or universal codecs:

| Engine | Codec | Use |
| --- | --- | --- |
| `php` | `workflow-serializer-y` | Legacy PHP SerializableClosure payloads with byte-escape encoding. |
| `php` | `workflow-serializer-base64` | Legacy PHP SerializableClosure payloads with base64 encoding. |

## Round-trip categories

The contract sorts every value that can appear on the wire into one of
three categories. The category determines whether the value crosses the
boundary unchanged, crosses with a documented loss, or requires an
explicit adapter the workflow author writes before encode.

### Clean round-trip

These values have direct branches in the fixed Avro Value schema and
round-trip with identical observable behaviour:

| Wire shape | Go type | PHP type | Python type | Rust type | TypeScript type |
| --- | --- | --- | --- | --- | --- |
| `null` | `nil`, including nil pointers, interfaces, supported slices, and supported string-keyed maps. Typed decoding into `[]byte` yields a nil slice. | `null` | `None` | `AvroValue::Null` | `null`. A top-level `undefined` (a function that returns nothing) encodes as `null`. Decoding always yields `null`, never `undefined`. |
| `boolean` | `bool` | `bool` | `bool` | `AvroValue::Boolean(bool)` | primitive `boolean` |
| `integer` | Signed integer types and unsigned integer types through `math.MaxInt64`. `uintptr` and `time.Duration` require explicit conversion. Decoding into `any` yields `int64`. | `int` | `int` | `AvroValue::Long(i64)` | A `number` accepted by `Number.isSafeInteger()`, other than `-0`, or a `bigint` in the signed 64-bit range. Decoding yields `number` by default; see [TypeScript `LongValue` decoding](#typescript-longvalue-decoding). |
| `double` | Finite `float32` and `float64`, including negative zero | `float` | `float` | `AvroValue::Double(f64)` | Every other finite `number`, including `-0` and integral values outside the safe-integer range |
| `string` | UTF-8 `string` | `string` | `str` | `AvroValue::String(String)` | A well-formed `string` (`String.prototype.isWellFormed()`) |
| `bytes` | Non-nil `[]byte`. Typed decoding of zero-length bytes yields a non-nil empty slice. | `AvroBinaryValue` | `bytes` | `AvroValue::Bytes(Vec<u8>)` | `Uint8Array`, including a Node.js `Buffer`. Decoding yields a plain `Uint8Array`. |
| `ArrayValue` | Go arrays and non-nil slices other than byte slices | indexed `array<int, mixed>` | `list[Any]` | `AvroValue::Array(Vec<AvroValue>)` | A dense `Array` with no holes and no extra own properties |
| `MapValue` | String-keyed maps and structs using `json` field names | associative `array<string, mixed>` or `AvroMapValue` | `dict[str, Any]` | `AvroValue::Map(BTreeMap<String, AvroValue>)` | A plain object (prototype `Object.prototype` or `null`) whose own properties are enumerable, string-keyed data properties, or a `Map` whose keys are all strings. Decoding yields a plain object. |

The Avro codec selects a named branch for every value, so booleans cannot be
inferred as numbers and bytes cannot be inferred as text. New PHP-authored v2
payloads write the default `payload_codec: "avro"` envelope; workers and
control-plane clients exchange JSON HTTP documents whose durable payload
envelopes are explicitly tagged `payload_codec: "avro"`.

For PHP producers, the supported set is exactly `null`, `bool`, `int`, finite
`float`, valid UTF-8 `string`, `AvroBinaryValue`, list arrays, and string-keyed
map arrays (or `AvroMapValue`). Every nested value must come from the same set.
The encoder uses `array_is_list()` to distinguish a list from a map; it does not
treat an object as a map.

Go sorts map keys by their UTF-8 bytes when encoding and accepts valid map
entries in any wire order. Non-nil empty collections keep their array, map, or
bytes branch. A nil collection uses null. Use PHP `AvroMapValue::fromPairs([])`
for an empty map and `AvroBinaryValue::fromBytes('')` for empty bytes. An empty
native PHP array represents an empty list.

When a Go map has string keys `"0"` and `"1"`, a PHP activity can preserve
those keys by returning the decoded `AvroMapValue` adapter. Converting the
adapter to a native sequential PHP array selects the array branch. The
Go-to-PHP activity fixture must assert that the adapter path returns the map
branch and both original string keys.

Typed Go struct decoding ignores unknown field names by default. Tests can
request strict decoding, which reports `unknown_field`. Any language consuming
that struct's wire payload sees a map.

### TypeScript mappings

JavaScript has one `number` type, so the encoder chooses the branch from the
value. A `number` that `Number.isSafeInteger()` accepts selects `LongValue`,
except `-0`, which selects `DoubleValue` to keep its sign. Every other finite
`number` selects `DoubleValue`. That includes an integral value outside
±(2^53−1), such as `2 ** 60`, because the JavaScript value is already a binary64
approximation. A `bigint` selects `LongValue` and must fit the signed 64-bit
range.

An empty object `{}` selects `MapValue` and an empty array `[]` selects
`ArrayValue`, so TypeScript has no empty-collection ambiguity of the kind PHP
has. The encoder writes map entries sorted by their UTF-8 bytes, as Go does,
whatever the object's own key order. JavaScript enumerates integer-like keys
first, so insertion order cannot be the wire order. Decoding accepts entries in
any wire order. It defines each entry as an own data property, with
`Object.fromEntries` semantics. A `__proto__` key becomes an ordinary own
property and never changes the decoded object's prototype. Keys such as `"0"`
and `"1"` stay strings, so the Go-to-PHP map fixture's keys survive a TypeScript
hop unchanged.

The encoder reads only own enumerable string-keyed data properties. It never
calls `toJSON`, `valueOf`, a getter or a `Proxy` trap on behalf of the author.
An accessor property is refused instead of invoked. An acyclic object reached
twice through different paths is encoded twice, and decoding yields two
distinct objects, so object identity does not cross the boundary. A cycle is
refused.

#### TypeScript `LongValue` decoding

Untyped decoding always yields a `number` for `LongValue`. A `LongValue` outside
`Number.MIN_SAFE_INTEGER` to `Number.MAX_SAFE_INTEGER` (±(2^53−1)) is refused
with `unsafe_integer`. It is never rounded, and it is never returned as a
`bigint`. A consumer that handles signed 64-bit identifiers chooses one of two
explicit revivals:

- The `bigint` decode mode makes every `LongValue` in the payload a `bigint`,
  including `0n` and `7n`.
- A Standard Schema adapter declared for a field receives that field's exact
  64-bit value and returns the application's type, for example a `bigint` or a
  decimal string.

The decoded type therefore never depends on the magnitude of the value. The
TypeScript SDK must not decode `LongValue` into a `number | bigint` union. The
reasons are:

- A union that switches at 2^53 passes every test that uses small values, then
  changes type at the first large identifier in production. `+`, `===`,
  `JSON.stringify` and `typeof` all behave differently for `bigint`, and the
  switch happens only for some runs.
- Always decoding `bigint` is lossless but penalises the common case. Most
  integers in payloads are counts, indexes and small identifiers. A `bigint`
  cannot be mixed with `number` arithmetic, `JSON.stringify` throws on it, and a
  TypeScript-to-TypeScript round trip of `3` would return `3n`.
- `number` with refusal keeps the TypeScript-to-TypeScript round trip exact for
  every integer a `number` holds exactly. It never loses precision silently.
  The refusal is a consumer-side payload decode failure, which every SDK
  reports as a recoverable workflow failure
  ([payload decode recovery](https://github.com/durable-workflow/.github/issues/534)).
  An unadapted large value stops the workflow task visibly instead of letting
  workflow code compute on a rounded value.

The decode mode and schema adapters are part of the workflow's code. Changing
them changes the values replay produces, so the change needs the same
versioning as any other workflow code change.

### Round-trip with documented coercion

These values decode across languages but to a different concrete type
on the receiving side. Workflows that need the original concrete type
must adapt the value back at the consumer.

| Producer | Wire shape | Consumer | Coercion |
| --- | --- | --- | --- |
| PHP `int` outside the JS-safe range (above 2^53-1) | Avro `long` | Python `int` | The Avro path retains all signed 64-bit integer values. Avoid routing these values through JSON processors that coerce all numbers to floating point. |
| Python `IntEnum` / `StrEnum` | Avro `LongValue` / `StringValue` | PHP `int`/`string` | The receiver sees the adapted primitive. Re-attach the enum class on the consumer side if it is significant. |
| Python `Decimal` | Avro `StringValue` (via `to_avro_payload_value`) | PHP `string` | The receiver must re-parse to its money/fixed-point type. |
| Python `datetime` / `date` / `time` | Avro `StringValue` containing ISO 8601 text | PHP `string` (parse with `Carbon`/`DateTimeImmutable`) | Time zone is preserved when the producer emits a tz-aware `datetime`; naive datetimes are wire-ambiguous and SHOULD be avoided. |
| Python `UUID` | Avro `StringValue` | PHP `string` | Parse on the consumer with `Ramsey\Uuid\Uuid::fromString()` or equivalent. |
| Empty PHP `array` `[]` | Avro `ArrayValue` | Python `list` | PHP uses `array_is_list()`, so `[]` is a list. Use `AvroMapValue::fromPairs([])` when the intended value is an empty map. |
| Go `time.Time` | Avro `StringValue` containing RFC 3339 text with an offset and up to nine fractional digits | PHP `string`, Python `str`, Rust `String` | Use an explicit consumer-side time adapter when a time object is needed. Preserve the text when the consumer's time type has lower precision. |
| Go, PHP, Python or Rust integer outside ±(2^53−1) | Avro `LongValue` | TypeScript, default `number` mode | Refused with `unsafe_integer`. Decode the payload in `bigint` mode, or revive the field through a Standard Schema adapter. |
| TypeScript `bigint` | Avro `LongValue` | TypeScript, default `number` mode | Values within ±(2^53−1) return as `number`. Larger values are refused unless the consumer uses `bigint` mode or a field adapter. |
| TypeScript `number` with an integral value, including one written `7.0` | Avro `LongValue` | Go `int64`, PHP `int`, Python `int`, Rust `i64` | JavaScript cannot tell `7` from `7.0`. A producer that needs the double branch for an integral value uses the SDK's explicit double adapter. |
| Go, PHP, Python or Rust double with an integral value, such as `7.0` | Avro `DoubleValue` | TypeScript `number` | The consumer sees `7`. Forwarding that `number` from TypeScript re-encodes it as `LongValue`. Forward the original envelope, or use the explicit double adapter, when the double branch must survive. |
| TypeScript integral `number` outside ±(2^53−1) | Avro `DoubleValue` | Go `float64`, PHP `float`, Python `float`, Rust `f64` | The value was already a binary64 approximation in JavaScript. Send a `bigint` when the exact integer matters. |
| TypeScript `Map<string, V>` | Avro `MapValue` | TypeScript plain object | Decoding never produces a `Map`. |
| TypeScript Node.js `Buffer` | Avro `BytesValue` | TypeScript `Uint8Array` | Decoding never produces a `Buffer`. Wrap the result with `Buffer.from(bytes.buffer, bytes.byteOffset, bytes.byteLength)` when a Node.js API needs one. |

The Go codec applies its built-in RFC 3339 mapping to a `time.Time` value or
destination. A Go decoder targeting `any` receives the string branch as
`string`. An application can also pass an RFC 3339 string directly.

For a portable duration, an application can define a field such as
`timeout_ns` with a signed 64-bit nanosecond value. It uses the regular Avro
`long` branch. Go, PHP, Python, and Rust can pass the integer as data. Before
converting to a language duration type, check its range and precision. In
Python, for example, use integer arithmetic and check for a whole number of
microseconds before converting to `timedelta`. Calendar intervals need an
application-specific representation.

### Requires an explicit adapter at the call site

These values are not universal-codec payload safe. The producer MUST adapt
them to a value in the clean round-trip set before encode, or the
encoder raises:

- Python `dataclasses` instances (use `to_avro_payload_value`,
  `dataclasses.asdict`, or a hand-written serializer)
- Python `attrs` classes (the SDK's `_attrs_payload_dict` helper covers
  them, but the producer is still opting in)
- Python `pydantic` models (the SDK calls `model_dump(mode="json")`;
  any custom `to_dict` should match that contract)
- Python `pendulum` values (convert with `.isoformat()`)
- Python `bytearray` (convert to native `bytes`, which uses Avro `BytesValue`)
- Python `set` / `frozenset` (convert to a sorted `list`)
- Python custom objects without a registered adapter
- PHP `stdClass`, domain objects, and every other arbitrary object (the encoder
  does not inspect object properties or call `jsonSerialize`; explicitly
  convert the object and every nested value to a supported associative array
  before scheduling the activity or workflow)
- PHP closures and resources (rejected unconditionally)
- PHP `BackedEnum` values (convert to `->value` before scheduling)
- PHP Eloquent models, `ModelIdentifier` values and Eloquent collections
  (pass the model key and load the model inside the activity; the
  `unsupported_value_type` message names the model class)
- Go `time.Duration` and other language-native duration or interval objects
  (adapt explicitly to the application's documented field representation).
- TypeScript class instances, including those that define `toJSON`, such as
  `Date`, `URL`, `Temporal` values and domain classes (the encoder does not call
  `toJSON`; convert explicitly, for example with `date.toISOString()`)
- TypeScript functions, symbols (as values or as property keys), and
  `undefined` anywhere inside a value (an object property whose value is
  `undefined` is refused rather than dropped)
- TypeScript `Set`, `WeakMap`, `WeakSet`, `Promise`, `Error`, `RegExp`, boxed
  primitives such as `new String("x")`, `ArrayBuffer`, `DataView`, and typed
  arrays other than `Uint8Array` (failures cross the boundary through the
  failure envelope, not as payload values)
- TypeScript values with cycles, sparse arrays (arrays with holes), `NaN` and
  `±Infinity`, and strings or map keys containing lone surrogates.

Go reports stable call-site codes for invalid mappings:

| Input | Code |
| --- | --- |
| An unsigned value above `math.MaxInt64` | `integer_overflow` |
| NaN or either infinity | `non_finite_float` |
| Non-UTF-8 strings or map keys | `invalid_utf8_string` |
| Maps whose key type is neither `string` nor a named string type | `invalid_map_key` |
| Implicit duration adaptation or a Go time offset with a seconds component | `unsupported_value_type` |

TypeScript reports these stable call-site codes. It reuses Go's code wherever
the meaning is the same:

| Input | Code |
| --- | --- |
| A `bigint` outside the signed 64-bit range | `integer_overflow` |
| `NaN` or either infinity | `non_finite_float` |
| A string or map key containing a lone surrogate | `invalid_utf8_string` |
| A `Map` with a key that is not a string, or an object with a symbol-keyed own property | `invalid_map_key` |
| A value that contains itself | `cyclic_value` |
| An array with a hole or with an own property that is not an index | `sparse_array` |
| A class instance (with or without `toJSON`), function, symbol value, nested `undefined`, accessor property or any other unsupported built-in | `unsupported_value_type` |
| Decoding a `LongValue` outside ±(2^53−1) in the default `number` mode | `unsafe_integer` |

Only the last row is a decode-side code. Decoding a string that is not valid
UTF-8 fails; the decoder never substitutes U+FFFD.

A producer that does not adapt one of these values gets a synchronous
`TypeError` (Python), an `InvalidArgumentException` with an
`unsupported_value_type` diagnostic (PHP), or a codec error whose `code` is one
of the codes above (TypeScript) at the call site. The producer-side
error occurs before an envelope is written and never crosses the worker
protocol; the workflow never advances on an unadapted value.

`WorkflowPayloadDecodeException` describes the other direction: v2 workflow
ingress wraps a consumer-side failure to decode a received command, signal, or
update payload in that exception, retaining the codec and underlying cause for
diagnostics. It is not raised for producer-side adaptation failures. This
separation is intentional: the encode boundary is where a workflow author can
choose how a language-specific shape is represented in durable history, while
the decode exception reports that received history could not be consumed.

## Decode limits

Every SDK bounds decoding, so a compact hostile frame returns a typed codec
error instead of exhausting the stack or memory. Binary Avro limits follow one
shared rule. The top-level value, each array item, each map key and each map
value count once toward the value limit. Wrapper records and union branches do
not count. A container at depth `d` is refused when `d` is at least the depth
limit, so a depth limit of 1 allows `[1]` but not `[[1]]`. An array or map block
count larger than the bytes left in the payload is refused before any item is
read. Protected plaintext over a limit reports `payload_plaintext_invalid`.

| Limit | Go | PHP | Python | Rust | TypeScript |
| --- | --- | --- | --- | --- | --- |
| Binary Avro values per payload (default) | 1,048,576 | 1,048,576 | 1,048,576 | 1,048,576 | 1,048,576 |
| Binary Avro nesting depth (default and ceiling; can be lowered, for example to 64) | 1,024 | 1,024 | 1,024 | 1,024 | 1,024 |
| Avro JSON nesting depth and values (the Server's bounds) | 64 and 16,384 | 64 and 16,384 | 64 and 16,384 | 64 and 16,384 | 64 and 16,384 |
| HTTP response body (default) | 16 MiB | 32 MiB | 128 MiB | 128 MiB | 32 MiB |

| Refusal | Code |
| --- | --- |
| More values than the value limit | `avro_value_limit_exceeded` |
| A block count larger than the remaining input | `avro_block_count_exceeds_input` |
| Nesting past the depth limit, and other malformed block headers | `invalid_payload_framing` |

The binary limits shipped in the
[Go](https://github.com/durable-workflow/sdk-go/pull/412),
[PHP](https://github.com/durable-workflow/sdk-php/pull/734),
[Python](https://github.com/durable-workflow/sdk-python/pull/569) and
[Rust](https://github.com/durable-workflow/sdk-rust/pull/578) SDKs. The
TypeScript SDK implements them from its first release. Its decoder keeps an
explicit stack and never recurses per nesting level, so the deepest allowed
payload decodes on any JavaScript engine's default stack. It reads each
response body as a stream and stops at the byte limit before decoding. The
32 MiB default suits Edge runtimes with small memory limits, and an application
can lower it.

The TypeScript tracking issue names a nesting depth of 64 and 16,384 values.
Those are the Server's Avro JSON bounds, which every SDK applies to Avro JSON
documents. Binary Avro uses the shared defaults, so the TypeScript SDK can
decode every history the other SDKs write. An application can lower the binary
limits to 64 and 16,384, or further. No SDK decodes binary Avro deeper than
1,024 levels.

## Frame boundaries

A binary payload holds exactly one Value. The `blob` is canonical standard
base64 (RFC 4648 section 4): padded, with no whitespace or line breaks, and with
zero padding bits. The bytes are the single-object magic `c301`, the 8-byte
CRC-64-AVRO fingerprint, and one datum, and the frame ends where the datum
ends. Every SDK refuses anything else with `invalid_payload_framing`:

- bytes left over after the datum, whether a stray byte, a second datum or a
  second whole frame;
- a datum that needs more bytes than the frame has;
- any other base64 spelling of the same bytes.

A decoder never returns the part of a frame it could read. A protected Value
frame follows the same rule; a malformed one is refused with
`payload_envelope_unsupported`. Avro JSON follows it too: text after the JSON
datum is refused (the `trailing-value` vector).

Refusal is the rule, rather than reading the first datum and ignoring the
rest, for four reasons:

- **A short length prefix leaves the rest of the value behind.** The string
  `late-child` written with a length of 8 has two bytes left over. A reader
  that ignores them returns `late-chi` and no error. A frame like that sat in
  the shared parallel-group fixtures until
  [.github PR 818](https://github.com/durable-workflow/.github/pull/818) removed it, as recorded in
  [.github issue 822](https://github.com/durable-workflow/.github/issues/822).
- **The SDKs must agree on the same bytes.** If one SDK truncates and another
  refuses, a history that replays under one fails under the other, and a
  payload that one worker accepts stops a worker in another language.
- **A frame is one datum.** Single-object encoding has no record separator
  and the payload envelope has no field for a second value, so leftover bytes
  are never a valid second value. They are always damage.
- **Damage surfaces where it happens.** A refused decode is a typed,
  recoverable workflow-task failure. A truncated value flows into workflow
  code and shows up later, if at all, as a wrong result.

The shared vectors pin the rule. Every SDK decodes the `trailing_bytes` case
of `resources/protocol/avro-value-v1-golden.json` in its own tests. The
[framing vectors](https://github.com/durable-workflow/.github/blob/main/conformance/payloads/avro-value-framing-v1.json)
add short length prefixes, a second datum, a second frame, and leftover
bytes after each container kind. The
[codec differential check](https://github.com/durable-workflow/.github/blob/main/conformance/codec-differential/README.md)
decodes every shared fixture blob, with leftover-byte, truncation and base64
probes derived from each, through the Go, PHP, Python, Rust and TypeScript SDKs,
and fails when they disagree.

## Test surfaces

The round-trip contract is exercised in CI from three places. A change
to any of the three SHOULD be co-landed with a change to the other two
when it crosses category boundaries:

- `sdk-python` — `tests/test_serializer.py` covers Python encode/decode
  for every category and the producer-side rejection of unadapted
  values.
- `sdk-python` — `tests/integration/test_polyglot.py` exercises real
  PHP↔Python interop through a running server and asserts the
  receiving language observes the documented coerced type.
- The sample app (`sample-app`) `polyglot/` smoke runs two scenarios
  end to end against the standalone server: a Python-authored workflow
  on a separate Python image, and a PHP-authored workflow on a real
  Laravel + `durable-workflow/workflow` PHP worker that schedules
  activities handled by a separate Python worker. Both scenarios
  assert that activity arguments and results round-trip with the
  documented codec envelope. The smoke is wired into the sample-app
  `polyglot-validation` GitHub Actions workflow on every push and
  pull request and fails fast if the PHP worker is removed or refuses
  to register on the polyglot task queue.

The sample app's polyglot smoke is a release gate alongside the
sdk-python integration tests: a regression in either is a release
blocker for both packages.

`sdk-typescript` codec tests must cover every TypeScript row, refusal code and
decode limit above, and decode the shared golden vectors in
`resources/protocol/avro-value-v1-golden.json` byte for byte, before the SDK
enters the polyglot matrix.

The [Go byte-slice change](https://github.com/durable-workflow/sdk-go/pull/15)
adds the typed nil and empty bytes assertions. Go qualification needs
byte-exact shared Avro fixtures and Go mapping cases
for int64 limits, unsigned overflow, negative zero, non-finite float
rejection, nil and empty collections, sorted map keys, and time strings
with an offset and fractional seconds. It also needs a published-artifact
round trip through a PHP activity with a Go map containing integer-like
string keys. See the [Go mapping and shared fixtures issue](https://github.com/durable-workflow/workflow/issues/1380).

## Operator guidance

Operators of polyglot fleets SHOULD:

- Use `avro` as the universal payload codec for every v2 SDK and service.
- Treat the `Requires an explicit adapter` set as a workflow-author
  contract, not a runtime fallback. The SDKs deliberately fail closed
  rather than guess at a serialisation for these values.
- Audit search attributes and memos with the same categories. They
  cross the same payload boundary, and the same adapters apply.

The public [Avro Value protocol](https://durable-workflow.github.io/docs/polyglot/avro-value-protocol/)
guide describes the wire frame and value policy that these mappings target.
