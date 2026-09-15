The REST API of this Libre Accounting instance. Request bodies can be JSON, form-encoded or multipart, and responses are always JSON.

## Authentication

HTTP Basic, with the email and password of a user. The user needs the `read-api` permission, and for each call the permission of its area: read for GET, create for POST, update for PATCH and enable/disable, delete for DELETE.

## Company

Each call works in one company: the one in `?company_id=`, else the one in the `X-Company` header, else the first enabled company of the user.

Contacts and documents check permissions by type, so send `search=type:customer` or `search=type:vendor` on every contacts call, and `search=type:invoice` or `search=type:bill` on every documents call.

## Lists

- `page` picks the page and `limit` sets its size, which defaults to the list limit in the company settings (25 out of the box).
- `sort=<column>&direction=asc|desc` sorts the list. Send both.
- `search` filters the list:
  - `key:value` or `key=value`, and `>`, `>=`, `<`, `<=`
  - several values: `status:sent,viewed`
  - a space means AND; `or`, `not` and parentheses work too
  - quotes around values with spaces: `name:"Acme Ltd"`
  - a bare word searches the text columns
  - dates by year, month or day: `issued_at:2026-03`
- An unknown key or a syntax error in `search` drops the whole search, and the list comes back unfiltered.
- `links.next` leaves out your query string, so add `search` and `limit` to it again.

## Updates

PATCH validates the record like a create does, so send every required field, not only the ones that change.

## Responses

- A record is `{"data": {...}}`. A list is `{"data": [...], "links": {...}, "meta": {...}}`.
- Create returns 201 with the record and its URL in `Location`. Delete returns 204 without a body.
- Dates are ISO 8601 in the company's timezone. Amounts are numbers, with a `*_formatted` string next to them.
- An error is `{"message": "...", "status_code": ...}`. A 422 adds `errors`, with the messages for each field.
- The instance allows 60 requests a minute across all users by default. Over that, calls return 429 with `Retry-After`.
