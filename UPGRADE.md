# Upgrade guide

## Upgrading to 1.1.2

1.1.2 is a security release for the 1.x line. It fixes
[GHSA-2hg6-fhc4-xf8g](https://github.com/durable-workflow/workflow/security/advisories/GHSA-2hg6-fhc4-xf8g)
and
[GHSA-jxp2-f3xw-mgpf](https://github.com/durable-workflow/workflow/security/advisories/GHSA-jxp2-f3xw-mgpf).
Nothing changes for applications that never call `Workflow\Webhooks::routes()`.

### Webhook authentication fails closed

The shipped configuration no longer defaults `workflows.webhook_auth.method`
to `none`. With no method configured, the start and signal webhook routes
refuse every request with `503 Webhook authentication is not configured.` and
log the misconfiguration once per process.

Choose a method in `.env`:

```dotenv
# A shared token, sent in the Authorization header (or WORKFLOW_WEBHOOKS_TOKEN_HEADER)
WORKFLOW_WEBHOOKS_AUTH_METHOD=token
WORKFLOW_WEBHOOKS_TOKEN=a-long-random-value

# Or an HMAC-SHA256 signature of the request body, sent in X-Signature
# (or WORKFLOW_WEBHOOKS_SIGNATURE_HEADER)
WORKFLOW_WEBHOOKS_AUTH_METHOD=signature
WORKFLOW_WEBHOOKS_SECRET=a-long-random-value

# Or your own Workflow\Auth\WebhookAuthenticator implementation
WORKFLOW_WEBHOOKS_AUTH_METHOD=custom
WORKFLOW_WEBHOOKS_CUSTOM_AUTH_CLASS="App\Webhooks\MyAuthenticator"
```

To keep accepting unauthenticated webhook requests on purpose, set
`WORKFLOW_WEBHOOKS_AUTH_METHOD=none`. Anyone who can reach the routes can then
start workflows and send signals.

If your application published `config/workflows.php`, your copy still has
`env('WORKFLOW_WEBHOOKS_AUTH_METHOD', 'none')` and keeps accepting
unauthenticated requests. Change that default to `null`, or set the
environment variable explicitly.

### Token and signature authentication need a credential

`token` authentication with an empty or missing `WORKFLOW_WEBHOOKS_TOKEN` used
to accept requests that sent no token header. It now refuses every request
with `503` and logs a warning. `signature` authentication with an empty or
missing `WORKFLOW_WEBHOOKS_SECRET` also refuses every request with `503`
instead of accepting signatures made with an empty key.

Requests with a wrong or missing credential still get `401 Unauthorized`.
