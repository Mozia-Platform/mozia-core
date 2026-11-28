# Schema validation: required fields

A field declared with `"required": true` in a collection's `schema.fields` must have a
**value**, not just a key. Before issue #26 it only had to be present: `""`, `"   "` and
`null` were accepted on create and stored as `null`, and an update could set a required
field to `null`.

## The rule

| Operation | Required field omitted | Required field sent as `null`, `""` or whitespace |
|---|---|---|
| `POST …/records` (create) | **422** | **422** |
| `PATCH …/records/{id}` | allowed, stored value kept | **422**, stored value kept |
| `PUT …/records/{id}` | allowed, stored value kept | **422**, stored value kept |

The refusal is the same one an omitted field always got:

```json
{
  "success": false,
  "message": "Validation failed.",
  "code": "VALIDATION_ERROR",
  "errors": { "data.title": ["The title field is required."] }
}
```

A refused update writes nothing: the other fields in the same request are not applied.

## PUT merges, like PATCH

`PUT` and `PATCH` are the same endpoint (`RecordController::update`), and
`RecordService::update` merges the fields sent into the stored data. `PUT` is **not** a
full replacement: fields you leave out keep their values. That is unchanged; the required
rule follows it, so `PUT` treats required fields exactly as `PATCH` does.

## What counts as a value

| Type | Blank (refused when required) | Accepted |
|---|---|---|
| `string`, `text` | `null`, `""`, whitespace only | any other string, including `"0"` |
| `number`, `integer` | `null` (and `""`, which arrives as `null`) | `0`, `0.0` |
| `boolean` | `null` | `true` and **`false`** |
| `array` | `null` | any list, including `[]` |
| `object` | `null` | a non-empty object (see below) |
| `date` | `null`, `""`, whitespace only | a parsable date string |
| `relation` | `null` | an existing id (`one`), a list of existing ids (`many`, `[]` included) |

Falsy values are values. `0` and `false` are never treated as missing.

`[]` is accepted for a required `array` (and a required `many` relation) because it is a
value: "no tags" is an answer, not an omission. If an application needs at least one
element, it has to check that itself; the schema has no `min` rule.

An empty object `{}` is refused for an `object` field, required or not, as a **type** error
("must be of type object"). PHP decodes `{}` and `[]` to the same empty array, and an empty
array is a list. That predates issue #26 and is not changed by it.

## Optional fields

Unchanged. An optional field may be omitted, sent as `null` on create, and cleared by
sending `null` on update; the key is stored with a `null` value.

## Request normalisation

Laravel's global `TrimStrings` and `ConvertEmptyStringsToNull` middleware run on every
request, JSON bodies included, and recursively inside `data`. Every string is trimmed and
`""` becomes `null` before Core validates it, which is why `""` and whitespace reach the
validator as `null`. This applies to optional fields and nested values too:
`" padded "` is stored as `"padded"`, and `{"k": ""}` as `{"k": null}`.

That normalisation is **not** changed here; whether record strings should be stored
exactly as sent is a Core 1.2.0 question. The validator does not depend on it: a string
that is empty after trimming counts as blank for a required field even if it reaches the
validator un-normalised.

## For SDK users

Every published SDK already surfaces a 422 as an error with `code` `VALIDATION_ERROR` and
`errors["data.<field>"]`, the same path an omitted field takes. A client that used to send
`""` or `null` for a required field now gets that error instead of a stored `null`.

Records written before this change may already hold `null` in a required field. They
still read normally, and an update that leaves the field out still succeeds; an update
that sends the field must give it a value.
