# Owner app API (`/api/v1`)

Everything below answers JSON, needs `Authorization: Bearer <token>` (except sign-in), and acts for the person who
signed in, at their current branch. A token never does more than its person may do today.

## Sign in / out

`POST /api/v1/auth/login` — `{ "email", "password", "device_name" }`

```json
{ "data": { "token": "…", "expires_at": "2027-03-01T10:00:00+05:30",
            "abilities": ["dashboard:read", "reports:read", "alerts:read", "orders:read"],
            "user": { "name": "…", "email": "…" } } }
```

Same checks as the website (5 wrong tries lock the account for a while, deactivated / unverified / suspended /
lapsed accounts are refused, the platform administrator is refused). Errors are `422` with `errors.<field>`.
The token lasts 90 days; `abilities` is exactly what this person may use, so hide screens the app was not given.

`POST /api/v1/auth/logout` — deletes this phone's token only.

## Reading the day

| Call | Ability | Answers |
|---|---|---|
| `GET /owner/dashboard` | `dashboard:read` | `sales` (today, count, yesterday, change %, month, open orders), `floor` (tables by status), `kitchen` (lines by stage, late), `unread_alerts`. A block is missing when the person may not see it. |
| `GET /owner/sales?from=&to=` | `reports:read` | one row per day (`date`, `bills`, `total`), totals, average bill, top 5 dishes. Default last 7 days, at most 92. |
| `GET /owner/alerts?unread=1&limit=30` | `alerts:read` | the bell: `unread`, `items[]` |
| `POST /owner/alerts/{id}/read` | `alerts:read` | marks one read (404 if it is not theirs) |
| `GET /owner/staff` | `staff:read` | this branch's people, role, active, last seen |
| `POST /owner/devices` — `{ token, label }` | `alerts:read` | registers the phone's Firebase token so alerts buzz it |
| `DELETE /owner/devices` — `{ token }` | `alerts:read` | stops notifying that phone |

Already there from before, same token: `GET /orders`, `GET /orders/{id}`, `PUT /orders/{id}/status`,
`GET /menu`, `PUT /menu/{dish}/availability`, `GET /tables`, `GET /me`.

Limits: 60 calls a minute per token; sign-in 20 a minute per address.
