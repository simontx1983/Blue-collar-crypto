# Fixture contract for scripts/tests/impact-map.test.sh

Not a real contract. Each heading is one endpoint the fixture plugins
register; the tests rename or remove registrations to exercise drift.

#### `GET /bcc/v1/things/search`

#### `GET /bcc/v1/things/{id}`

#### `GET /bcc/v1/widgets/popular`

#### `GET /bcc/v1/widgets/{id}`

#### `GET /bcc/v1/gadgets/items`

#### `GET /bcc/v1/fx/:slug`

#### `POST /bcc-trust/v1/endorse`

#### `PATCH /bcc/v1/prefs`

#### `POST /bcc/v1/ping-raw`

#### `PUT /bcc/v1/wild`

#### `GET /bcc/v1/files/{path}`

#### `GET /bcc/v1/files/a/b`

#### `GET /bcc/v1/many/{a}/{b}/{c}/{d}/{e}/{f}`
