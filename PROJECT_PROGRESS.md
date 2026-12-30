# WP Agentra — progress

Last updated 2026-12-30 (0.16.1). Companion to [`PRODUCT_SPEC.md`](PRODUCT_SPEC.md).

## Platform 0.16.1 and plugin 3.9.13 - WordPress reads and edits

- Hub MCP, the site tools API and the assistant check inputs before proposing
  a change. Missing ids on page and post reads use the list endpoint even on
  older connectors. Explicit invalid ids are refused. Viewer access stays
  restricted because the connector reads content with WordPress admin rights.
- An edit requires a path, nonempty literal search and string replacement.
  An empty replacement is valid. Existing approvals stay single-use, and
  Alerts keeps the original failure alongside guidance for the next request.
- With no pinned storage, the connector checks PHP and WordPress temp paths
  and the hosting account's tmp directory and parent of the document root.
  Edit and restore use the same private stage, mount validation and atomic
  rename. A host with no usable private directory still needs configuration.
- Regression tests exercise two filesystems, backup and restore, permissions,
  older pending requests and Persian mobile Alerts. The browser suite follows
  the shipped Persian UI including migrated language preferences and local fonts.

## Platform 0.16.0 - theme ZIP upload and site tools page

- `/site/:id/tools` lists installed themes, previews and activates them, and
  runs any connected tool under the existing manager and approval rules.
- `POST /v1/sites/:id/theme-upload` accepts a theme ZIP of up to 16 MB, finds
  the theme in folders or nested ZIPs, and rebuilds it under one folder. The
  site downloads it once from `/v1/theme-packages/<ticket>.zip`. The package
  waits in server memory, so this needs one server process, and the site must
  be able to reach this server's public address.

## Platform 0.15.3 - bundled font, optional challenge solver, Iran deploy files

- `hub/public/fonts` now holds the Vazirmatn files that the stylesheet asks for.
- `FLARESOLVERR_URL` turns on a FlareSolverr fallback for paired sites whose
  Cloudflare challenges this server. Off by default and tested against fakes
  only; no real FlareSolverr or challenged site has been tried.
- `deploy/setup-iran.sh`, `deploy/iran-env.example` and
  `docs/IRAN_DEPLOYMENT.md` describe the Iran deployment.

## Platform 0.15.0 - temporary post draft permission

- A site owner can grant a new or existing MCP token 24, 48, or 72 hours to
  create new WordPress post drafts on one local site. `site_tools` reports
  the active permission and the permitted fields. WordPress supplies the
  created draft ID, which the hub records in the audit log.
- File grants keep their existing scope. The post draft permission preserves
  approval for other statuses, existing posts, and already queued requests.
  It uses the connector's existing `create_posts` tool.

## Platform 0.14.0 - edit window durations and plugin creation approvals

- The token form and renewal dialog offer 24, 48, and 72 hours. Existing
  grants keep their stored expiry and older clients can request shorter grants.
- Tool discovery lists the backed-up edit tools available to the active token.
  Plugin creation still queues an approval with an explicit reason, also shown
  on the pending request in Alerts.

## Platform 0.13.2 - temporary file edits when creating MCP tokens

- Owners can choose all files eligible for backed-up editing for 1 to 24
  hours when creating a token. The server stores the token and grant in one
  insert. The token stays bound to its selected site after expiry or early end.
- The owner can renew the window on the same site from the token list. The
  existing backed-up edit operation and approval checks apply.
- Local verification passed hub lint, the production build, all 58 browser
  tests, and 16 focused server and connector tests with PostgreSQL 16.

## Platform 0.13.1 / plugin 3.9.6 - private staging and approval results

- A WordPress admin can configure an existing private staging directory, or
  the host can set `CB_FILE_EDIT_STAGING_DIR` in `wp-config.php`. Each backed-up
  edit and restoration checks the web roots, access, device, and mount before
  replacing the file. Builds on the Iran server advertise its local ZIP.
- Alerts shows recent proposal decisions alongside the stored execution status.
  Managers can read the connector error for each request. A claimed request
  remains single-use.

## Platform 0.13.0 - temporary file edit scope

- A site owner can choose exact paths or all files supported by the connector's
  backed-up edit operation for one site and 1 to 24 hours. Existing path grants
  keep their scope. New all-file windows require an explicit request.
- Both edit tool names use the backed-up operation inside a temporary window.
  Existing matching proposals, file deletion, and restoration require approval.

## Platform 0.12.0 - batch approvals and temporary MCP file edits

- Alerts lets managers select individual pending requests, select all, or
  confirm the entire queue. The browser submits the confirmed IDs in order
  from oldest to newest using the existing one-time approval route. The page
  shows progress and keeps individual failures visible.
- Owners can grant an existing regular hub token 1 to 24 hours of backed-up
  editing for exact paths on one owned site. The server enforces expiry and
  permits early revocation. Existing pending requests still require approval.
- Temporary edits use the existing plugin 3.9.5 connector operation and leave
  the ordinary policy in force for other tools, files, and sites.
- Local verification passed for the hub build and lint, four browser tests,
  36 targeted server and PHP checks, and a standalone PostgreSQL migration and
  expiry check. The environment denied loopback access for the full HTTP suite.

## Platform 0.11.0 / plugin 3.9.5 — MCP approvals and scoped file edits

- Alerts shows the durable approval queue. Approval uses the stored arguments,
  claims a proposal once, and records connector and WordPress tool failures.
- A new MCP token can carry an owner-approved grant for one site and exact file
  paths. Every granted edit uses the plugin's backed-up operation and records
  the path, token ID, outcome, and backup ID in the site log.
- Plugin 3.9.5 stores snapshots in the WordPress database before replacing files
  and checks the edited hash before restoration. A site on an older plugin
  can still use panel approval.
- Local verification: hub lint/build, both browser scenarios against the
  compiled hub with fixture responses, 54 targeted server/PHP checks, and a
  standalone PostgreSQL 16 check of token migration and one-time approval
  claims. Loopback access was denied for the full HTTP integration suite.
- Live GemPino still advertises only the original `edit_file`. The release is
  local and the pending GemPino edit has not been executed.

## Platform 0.10.0 — online payment with Aqayepardakht (2026-11-23)

- Gateway: Aqayepardakht API v2 on `panel.aqayepardakht.ir` (create →
  `/startpay/{transid}` → browser return → server-to-server verify). v3
  (`api.aqayepardakht.ir`) timed out from both servers and a workstation on
  2026-11-23; v2 answered from both (sandbox create ok; verify codes 0 unpaid,
  -10 amount mismatch). Amounts are toman. Client: `server/src/payments/aqayepardakht.js`
  (fetch seam `_setFetchForTests`).
- `invoices` table (`payments.schema.js`); `payments.store.js`: price from the
  plans table (`priceFor`: 12 months = 10 × monthly, the price page's promise),
  `settle()` locks invoice + subscription in one transaction (one period per
  paid invoice; renewals start at the paid period's end; failed → paid allowed
  when verify later says paid), `verifyAndSettle({final})` (a re-check while
  paying leaves pending; an unreachable gateway never fails an invoice).
- Routes: `POST /billing/checkout`, `GET /billing/invoices[/:id]`,
  `POST /billing/invoices/:id/recheck`, public `ALL /billing/aqayepardakht/callback`
  (redirects to `/app/billing?invoice=`), public `GET /billing/availability`,
  admin `POST /admin/users/:id/subscription` (manual grant). Expired paid period
  → 402 `subscription_expired` on site add.
- Security: removed `POST /billing/webhook` (any signed-in user could rewrite
  any account's plan/trial); pilot access once per account (409).
- Hub: real Checkout, Invoice, Billing (result banner, invoices, buy/renew),
  Pricing buy button when payment is live, admin manual-grant card; `http()`
  `isPublic` keeps a public 401 from forcing /login.
- Config: `AQAYEPARDAKHT_PIN` (both compose files). Privacy: service #11 in
  `docs/PRIVACY.md` and the hub privacy page.
- Verification: 541/541 server tests (PostgreSQL 16), hub lint/build, 52/52
  Playwright. Not verified: a real payment end to end (needs the merchant PIN
  and a registered callback domain on the gateway side).

## Platform 0.9.1 — assistant uptime, connector-mode-off check (2026-11-23)

- `gatherFacts` reads `monitors.siteAvailability()` before the unpaired early
  return; `facts.uptime` feeds the briefing line with the HTTP-only scope, and
  `assistant.facts.noMonitors` replaces the stale "monitoring is not built".
- `connector.ping` fails with `sites.connectorDisabled` when the plugin answers
  `connector:false` (key correct, Hub Connector Mode off — seen on
  alowp.ir/giftino); `mcpAddress` rethrows it, so no tool call is sent.
- Operational, same day: the Iran server's `ASSISTANT_API_KEY` was rejected by
  the gateway (401); it now uses the international server's key, which
  `gate.nabuxai.ir` accepts. `/opt/digiwp/.env` was backed up under
  `/root/backups/` first. game30t.com was re-paired with a reissued key.
- Verification: 528/528 server tests on PostgreSQL 16, hub lint/build.

## Platform 0.9.0 / plugin 3.9.4 — named connector refusals, key reissue (2026-11-23)

- Trigger: game30t.com (Iran server) refused every signed call with WordPress
  `rest_forbidden` 401 — ping, `tools/list`, `tools/call`, both signature
  schemes — while the server's key was unchanged since creation (checked
  against the pre-0.6/0.7/0.8 DB dumps) and the site had sent a signed report
  at 19:11 UTC. The remaining causes (key changed on the site, or the site's
  database refusing the nonce write — that same run reported "could not
  access filesystem") were indistinguishable from outside.
- Plugin: `cb_connector_signature_check()` returns true or a `WP_Error`
  (`cb_connector_unpaired`, `cb_signature_missing`, `cb_signature_expired` +
  `site_time`, `cb_signature_invalid`, `cb_nonce_replayed`,
  `cb_nonce_store_failed` → 503). The storage reason is reachable only after a
  valid HMAC. Ping uses it as its permission callback; both MCP transports put
  the reason in `error.data.reason`. Also braced the connector-scope branch in
  `cb_mcp_authenticate`.
- Server: `namedRefusal()` in `connector.js` maps reasons to `sites.connector*`
  keys; a named refusal skips the legacy-signature retry. `ConnectorError`
  keeps `upstreamStatus` and never answers 401 on our API (a site's 401 → 502):
  the hub treats a 401 as a lost session and was signing owners out.
- `POST /sites/:id/connection-key` (owner-only, `confirm: true`): new secret,
  `paired=false`, `status='checking'`, audit event without the key; the key is
  returned once. Hub: «کلید اتصال» card on the Hosting page (check connection
  for owner/admin, reissue for owner, hidden from viewers).
- Verification: 526/526 server tests on PostgreSQL 16 (new
  `connector-refusal.test.js` runs the real PHP check from all three sources),
  hub lint/build, 48/48 Playwright, `php -l` on all three plugin files.

## Platform 0.8.0 — admin role manages the site (2026-11-22)

- `loadManagerSite` (owner or admin) replaces `loadOwnerSite` on 24 routes in
  `routes/sites.js`, all monitor writes and offsite jobs; owner-only remains
  for authority, backup download token/stream, offsite targets, team.
  `setPolicy`/`setBackupPolicy`/`setHosting` are called with the site's owner
  id (they scope by `user_id`). Hub MCP lets admins run changes; sensitive
  tools still become proposals. Effective access for admin: `manage`.
- Verification: 517/517 server tests on PostgreSQL 16, hub lint/build,
  45/45 Playwright.

## Platform 0.7.0 — invite landing, cross-server account links, Digi (2026-11-22)

- Invitations: one link `/invite?token=` (`team.lookup` via public, token-gated,
  rate-limited `POST /auth/invitation`: site, role, address, `hasAccount`).
  Existing accounts sign in and accept (`POST /team/invitations/accept` now
  takes the token alone and returns `siteId`); new ones register with the
  token. Old `/register?invite=` links redirect when the account exists.
  Acceptance and the invite's account check match by mailbox
  (`canonicalEmail`). Verified in production first: the bodogame.com admin
  invite for an existing account was pending and its link led to register.
- Bug fixed: `config.publicPanelUrl` was empty on both production servers, so
  reset and invite emails linked to `http://localhost:8080`. It now falls back
  to `CORS_ORIGIN`; both compose files pass `PUBLIC_PANEL_URL`.
- Account links (`server/src/peer-link.js`, tables `account_links`,
  `account_link_codes`): a 10-char code (SHA-256, 10 min, once) made on one
  server is redeemed on the other over the signed relay (`/relay/link/redeem`,
  `/relay/link/revoke`). Hub MCP `list_sites` adds the linked account's sites
  as `peer:<id>` with `server`; `site_tools`/`call_site_tool` on them go to
  `/relay/mcp`, which acts only when its own row pairs exactly those accounts
  and runs the partner's own policy (`federated`: no second hop). Events say
  `via: hub-mcp-partner`. Account deletion revokes MCP tokens and the link.
  `PEER_PANEL_URL` names the partner panel in the UI.
- Digi: `hub/mascot/digiForm.ts` (anidoodle interactive piece, flat vector,
  original character), vendored host in `hub/mascot/engine/` (transparent
  canvas), built by `hub/scripts/build-mascot.sh` into
  `src/vendor/digi-mascot.js`, lazy-loaded by `DigiMascot.jsx` on login,
  register and invite. Targets: `data-anidoodle` name/email/password/reveal/submit.
- Verification: 516/516 server tests on PostgreSQL 16 (new
  `peer-link.test.js`), hub lint/build, 45/45 Playwright (new
  `invite.spec.js`); mascot states checked by eye in the browser (idle,
  reading, covering, peeking, cheering) and at 320 px.

## Platform 0.6.0 — dual-server reachability and the MCP menu (2026-11-22)

- `server/src/reachability.js`: `checkReach()` runs the public WordPress
  discovery here and asks the partner server (`POST /v1/relay/discover`,
  same HMAC as `/relay/forward`) in parallel. Result `reach = {checkedAt,
  route: direct|peer|null, servers:[{region, self, ok, reason}]}`, `intl`
  listed first. `/sites/discover` returns it; when neither side sees the
  site the 422 carries `details.reach`. Kept 15 min by address so `POST
  /sites` stores what discovery saw (`sites.reach` JSONB); a client that
  skipped discovery gets the check in the background.
- `peer-relay.js`: `pinRoute()` keeps a durable per-host `peer` road
  (loaded at boot by `sites.loadRoutes()`, updated by `setReach` and by the
  road a signed ping actually took, `noteRoute`). Mutations now take the peer
  when the direct connection never opened (`neverSent`: refused, DNS,
  connect timeout, TLS) — never after ECONNRESET/socket errors or timeouts.
- `POST /sites/:id/reach` (owner) re-checks and stores. Hub MCP `list_sites`
  carries `reach`. `SERVER_REGION=intl|ir` labels the report only.
- Hub: `SiteReach` component on onboarding (also on a failed discovery) and
  the site Hosting page with re-check; MCP tokens moved to their own page
  `/app/mcp` with a main-menu entry.
- Verification: 511/511 server tests on PostgreSQL 16 (new
  `reachability.test.js`, updated `peer-relay.test.js`), hub lint/build,
  40/40 Playwright.

## Platform 0.5.0 — Liquid Glass panel (2026-11-12)

- Owner explicitly requested a liquid-glass redesign on 2026-11-12. New
  `hub/src/styles/liquid-glass.css` loads after `panel.css` and changes only
  surface material (translucency, blur, rims, sheen, depth). Brand green,
  status/authority colours, layout and type are unchanged and still pinned.
- Spec: `hub/docs/liquid-glass-design-system.md` (tokens, three thicknesses,
  component treatments, accessibility gates: no-blur support, reduced
  transparency, more contrast, reduced motion).
- Fixes found in the same pass:
  - signed-out `/pricing` no longer calls `/billing/trial` (whose 401 bounced
    visitors to `/login`);
  - the marketing header and footer no longer overflow at 320/375px;
  - the hub nginx document now sends CSP/HSTS/XFO/nosniff/Referrer-Policy;
  - `/api/health` now proxies to the server's `/health` instead of 401.
- Verification: hub lint and production build; Playwright 38/38 (8 new
  cases in `hub/test/liquid-glass.spec.js`). The CSP was checked against a
  local nginx serving the production build: zero violations on `/`, `/login`,
  `/register`, `/pricing`, `/terms`, `/privacy`. Server code unchanged apart
  from the version number.

## Platform 0.4.2 — restore approved panel appearance (2026-11-05)

- Removed the Material CSS/ripple layer introduced by 0.4.0; restored main.jsx
  to the approved b354d61 entry point. Existing panel.css and Yekan font stay.
- Restored green light/dark tokens in browser checks. No new design introduced.
- REST/nonce/peer/MCP changes remain intact. Future panel redesign requires an
  explicit owner request; this preference is recorded in AGENTS.md.

## Platform 0.4.1 — REST connection compatibility (2026-11-05)

- Discovery now negotiates pretty/query/index.php REST paths; keeps the installation folder and existing public-address/DNS pinning safeguards.
- Signed ping selects a transport cached for 5 minutes (bounded to 256 hashed credential identities). A cold MCP call first tries read-only negotiation; legacy endpoints without ping still receive one normal MCP request. Mutating POSTs are never automatically retried; read-only peer retries remain supported. Signed redirects are not followed.
- Invalid/HTML ping responses cannot mark a site paired. Diagnostics distinguish 401/403/404/redirect/invalid response; onboarding asks for the public site URL, not a custom admin/login path.
- Scoped gate: 26 connector/address/error tests passed, including real local HTTP. Browser and full PostgreSQL integration gates run in CI.
- Read-only production discovery verified alowp.ir/baneh and digiwp.com with connector namespaces; signed production pairing was not verified. All-REST WAF restrictions require owner/host configuration. Plugin stays 3.9.2.
## Platform 0.4.0 — Material Design 3 (2026-11-05)

- `hub/src/styles/material.css` (loaded last): M3 colour roles from the DigiWP green mapped onto
  the frozen `--gd-*` names (light + `data-panel-theme="dark"`/`data-theme="ink"`), M3 shapes,
  elevation, type scale, pill buttons and nav indicator, outlined fields, snackbar toasts.
- Motion: page change is an M3 fade-through; `PageProgress` is the M3 linear indeterminate bar
  (no glow); skeletons breathe instead of shimmering; `lib/ripple.js` adds press ripples.
  Reduced motion turns all of it off.
- `--gd-primary` is now `#146c3a` (light) / `#8ad79b` (dark); the browser test asserts these.
- Verification: hub lint, build, 30 browser tests.

## Platform 0.3.0 — hub MCP and Iran ↔ international peer relay (2026-11-05)

- `POST /v1/mcp` (`server/src/routes/hub-mcp.js`): one MCP URL per account, personal
  `dwmcp_` tokens (SHA-256 stored, shown once, revocable; Bearer header or `?token=`).
  Tools `list_sites`, `site_tools`, `call_site_tool`. Policy mirrors `/sites/:id/actions`:
  members read-only, owner reads/changes, sensitive tools become a pending proposal
  (never relayed), mutating runs are recorded as `action` events with `via: hub-mcp`.
- Token management `GET/POST/DELETE /v1/account/mcp-tokens`; UI section on
  `/app/security`. Table `mcp_tokens`.
- Peer relay (`server/src/peer-relay.js`, `routes/relay.js`): connector ping, tool
  calls and `tools/list` go through `connectorFetch`; on connection-level failure or a
  non-JSON 403/451/502/503/504 they are re-sent via `PEER_RELAY_URL/relay/forward`
  (HMAC with `PEER_RELAY_SECRET`, 300 s window). The receiver forwards only
  `claude-bridge/v1` paths on public addresses (pinned DNS via `site-address.js`) with
  an allow-listed header set. Timeouts fall back only for read-only calls. A host that
  needed the peer is tried through it first for 30 minutes (in-process memory).
- Verification: 15 new tests; full server suite 462 tests on PostgreSQL 16 with the
  same 3 failures as `main` (they need built `dist/` artifacts); hub lint + build.


## Platform 0.2.1 — compact sidebar and variable typography (2026-11-02)

- Removed sidebar search/shortcut and panel hover underlines; keyboard focus remains visible.
- Site menu caption identifies the currently managed site's name/address.
- Authority is a compact label/help control. Its hover/focus/touch tooltip shows the actual level and matching explanation, including an honest unknown state; no permission changes.
- Logout and release version share a compact footer row.
- Self-hosted the smallest supplied variable WOFF2 (NoEn, 98,448 bytes), using weight range 100–950, width range 62.5–150%, swap and preload. Vite hashes the asset for immutable caching. Latin/code use system fallbacks; removed remote Google Fonts. Original font source directory removed after verifying the copied asset's hash.
- Platform packages/lockfiles: 0.2.1; plugin remains 3.9.1. Report/tag: `platform-v0.2.1`.
- Verification: hub lint/build and 30 browser cases; production deployment is tracked separately from GitHub publication.

## Platform 0.2.0 — 2026-11-02

- Hub and relay server version: **0.2.0** (previously 0.1.0). WordPress plugin
  remains **3.9.1**, since this release changes platform behavior and UI only.
- Redesigned account/site panels with a green brand, light/dark themes,
  searchable/collapsible vertical menus, mobile drawer and keyboard support.
- Client-side navigation and AJAX page refresh retain the shell, with a green
  top indicator tied to real loading/request lifetimes.
- WordPress onboarding retains installation subfolders, verifies the supplied
  REST address, shows the detected location and asks for confirmation.
- Panel footer shows the package version and links to the change report.
- Release tag: `platform-v0.2.0`. See [`CHANGELOG.md`](CHANGELOG.md) for the full
  report, verification links, boundaries and the last verified deployment state.
- The source changes were pushed to GitHub main (`745a9ab`, `27b0d6b`,
  `9129976`). Full CI passed; the last verified production deploy was refused
  by Coolify with HTTP 401. Production publication requires valid Coolify API
  authentication and a successful Deploy run.

The sections below retain the historical implementation reports.

## Done in this pass — the server can now actually drive a site

Everything needed was already built, and nothing connected it:

- `POST /sites/:id/actions` could relay **any** of the plugin's 58 tools, with an approval
  gate on the destructive ones. Working.
- `PATCH /sites/:id/authority` stored `report` / `confirm` / `auto`, and the seed even set a
  demo site to `auto`. **Nothing read it.** The column was written, returned by the API and
  rendered in the panel, and gated exactly nothing.
- `assistant.answer()` read three probes — `site_info`, `update_status`, `backup_list` —
  rendered a briefing, and stopped. It could describe a site and never touch one.

So the answer to "how much may the assistant do unattended?" was a question about a
capability that did not exist. Claude connected directly to the plugin had all 58 tools;
our own server had three reads.

### The assistant now calls tools

`assistant.js` gained a bounded tool loop. Tools are offered to the model as OpenAI-wire
function definitions, the model's requests are executed through the existing signed
connector, results are fed back, and it iterates until it answers.

Deliberate choices:

- **The tool schemas declare an open object rather than 58 hand-written parameter sets.**
  The plugin validates its own arguments and is the authority on their shape; re-declaring
  them here would be a second source of truth that drifts.
- **A refusal is returned to the model as the tool's result**, not thrown. "You may not do
  that without approval" is information it needs to answer usefully; hiding it produces an
  assistant that silently does nothing.
- **The step budget terminates the loop rather than nudging it.** The first version pushed
  a "that's enough tools now" message and continued with the tools still attached — against
  a model that requests a tool every turn, that loops forever, and the test that drives
  exactly that case caught it. It now makes one final call with the tools removed.

### Authority is enforced, in one place

New `src/authority.js` classifies every tool by consequence and answers whether a level
permits it:

| | `report` | `confirm` | `auto` |
|---|---|---|---|
| read (33 tools) | ✅ | ✅ | ✅ |
| mutating (17 tools) | proposed | proposed | ✅ performed |
| destructive (8 tools) | proposed | proposed | proposed |

- **Reading is allowed at every level.** Refusing to look is not caution, it is uselessness.
- **Destructive tools need a human at every level**, `auto` included — that is the whole
  reason the selector is three-way and not two-way.
- **An unknown tool is classified destructive.** New tools land in the plugin before they
  land here, and the failure that costs something is the one where an unclassified tool
  runs unattended.
- A refusal carries a *reason*, because "this needs your approval" and "I am only allowed
  to look right now" lead to different next steps.
- Proposals carry the real arguments, so approving one needs no retyping.
- `routes/sites.js` had its own literal list of sensitive tools; it now imports the shared
  set. Two lists that must agree are one list that will eventually disagree.
- Anything the assistant performs is written to the audit log with `by: 'assistant'` and
  the authority it acted under.

### Two real faults found on the way

**A circular import that only worked by luck.** `db.js` imported the events table's DDL
from `events.js`, which imports `db.js` for its query helpers. An ES module cycle does not
fail loudly — it works or explodes depending on which side is evaluated first. Importing
`events.js` first threw `Cannot access 'EVENTS_SCHEMA' before initialization` and took the
process down at boot; the server only started because of the order `index.js` happened to
use, and any new route or refactor could have broken it. The DDL now lives in
`src/events.schema.js`, which depends on nothing. Both import orders are proven to work.

**The one unguarded probe.** `gatherFacts` settles every connector call independently —
its stated premise is that a failing source must not blank the others — except the event-log
read, which was unwrapped. A database hiccup turned the whole assistant into a 500 instead
of an answer naming which part was missing. It is now settled like the rest.

### Tests

167 pass, up from 145.

- `test/authority.test.js` (12) — every level against every class, the unknown-tool default,
  an invalid level falling back to the most cautious one, no overlap between the three
  lists, and that no destructive tool is ever offered to the model.
- `test/assistant-tools.test.js` (10) — the loop end to end. Both hops are HTTP, so one
  `fetch` stub routed by URL covers the model call *and* the connector call, which means
  the connector's real signing and response handling run rather than a stand-in.

## The panel now shows proposals, and approving one runs it

Server-initiated work was only half a feature while the proposals stayed in the JSON. The
assistant would decline a change and describe it, the owner had no button, and `confirm`
was indistinguishable from `report` — the only way to act was to go and do it by hand.

`hub/src/pages/site/Assistant.jsx` now renders what the answer carries: what the assistant
already ran, and what it wants permission to run. Each proposal shows the real tool name,
its real arguments and the reason it was held, with a **تأیید و اجرا** button that posts
straight to `/sites/:id/actions` with `approved: true`. Sensitive proposals are marked as
such, so approving one is a deliberate act rather than a reflex.

Approving runs *the proposal* — the same tool, the same arguments — rather than a version
the panel retyped. That is the property the new test pins hardest.

`server/test/actions-approval.test.js` covers the seam over real HTTP: a sensitive tool is
held with 202 and never reaches the connector; the same tool with `approved: true` is
relayed with its arguments intact; a non-sensitive tool needs no approval; **every** tool
the shared policy calls sensitive is held by the route, not a subset; and the panel's
older `action` field still works alongside the assistant's `tool`, so neither caller
breaks silently.

The connector could not be stubbed directly — it is a module function, and ES module
bindings are read-only — so the stub sits one level lower and answers the HTTP call the
connector makes. That has the side benefit of running the connector's real signing and
response handling rather than a stand-in for them.

173 tests pass, up from 167.

## Remaining work

1. **The audit-log write is not covered by a test.** It is `.catch()`-swallowed by design
   and needs a real Postgres to observe; the tests run without one.
2. **`MAX_TOOL_STEPS` is a constant.** Five is right for a maintenance question; a "fix my
   site" flow will want more, and that should be a per-request budget rather than an edit.
3. ~~A proposal is not persisted.~~ **Done** — see the 2026-08-02 entry at the end.

## Validation

```bash
cd server && npm test           # 173 tests
node --test test/authority.test.js test/assistant-tools.test.js test/actions-approval.test.js

cd hub && npm run build         # the proposal UI compiles
```

## Needs you

**`ASSISTANT_URL` and `ASSISTANT_API_KEY`.** The assistant answers without them — from the
site's own readings, saying plainly that free-form questions are not available — but it
cannot call tools without a model to ask for them. The endpoint is OpenAI-wire, so
NabuGate serves it directly: point `ASSISTANT_URL` at the gateway and set `ASSISTANT_MODEL`
to an alias such as `nabu-smart`.

Nothing has been faked: with no gateway configured the tool loop simply never starts, and
the assistant says why.

---

## 2026-08-02 — the assistant now acts on a real site, and production had two databases

Everything below was found by running the deployed system rather than the test
suite. The suite was green throughout; none of these faults are visible from it.

### Two databases were answering to the same name

The most serious finding, and unrelated to the assistant.

A manual deployment from 30 July left a Postgres container, `digiwp-pg`, on the
application network with the network alias **`db`** — the same alias the
Coolify-managed database uses. Docker DNS returns every container holding an
alias, so `db` resolved to two addresses and connections round-robined between
two different databases.

The two were not copies. `digiwp-pg` held the real production data: three
accounts, including two real users, and the genuinely paired site
`account30t.com`. The Coolify-managed database held seed data only — 16 KB
against 3.4 MB. So roughly half of every real request was served by a database
that did not contain the requester, which presents as intermittent
"password authentication failed" and, worse, as a login that works one moment
and fails the next.

Resolved by dumping both (kept at `/root/cb-backups/`), restoring the real data
into the Coolify-managed database, and disconnecting `digiwp-pg` from the
network. The container is intact and stopped, not removed, so the step is
reversible. The stale `-manual` server and hub containers, which claimed the
same Traefik router names as the live ones and were returning 503 on
`api.digiwp.com` and `ai.digiwp.com`, were stopped for the same reason.

**Worth your decision:** `digiwp-pg` and the two `-manual` containers are now
idle. They can be removed once you are satisfied nothing was lost, but that is
your call, not one to make on your behalf.

### The demo WordPress had never had the plugin

The demo site received the connector as a bind mount of
`./wp-agentra.php`. That path resolves relative to wherever compose runs
— a checkout locally, and Coolify's application directory in production, which
holds the rendered compose file and nothing else. Docker does not treat a
missing bind source as an error; it creates it, as a **directory**. So the
plugins folder contained a directory named `wp-agentra.php`, WordPress
loaded nothing, and neither side logged anything.

"A real WordPress site to pair with the hub" is the entire purpose of that
service, and it had been untrue since deployment. The plugin is now baked into
the image and installed by an entrypoint on every start, so it no longer
depends on where compose is run.

### The approval path could not be reached

The system prompt told the model, at `report` and `confirm`, to "propose the
change in words instead". It did — a paragraph, no tool call, and therefore no
proposal. But a proposal only exists when the model **calls** a tool and the
server refuses it: that refusal is what captures the tool name and its real
arguments and puts an approve button in front of the owner.

Following the instruction produced exactly the outcome the approval feature
exists to prevent. The model is now told to always call the tool it intends,
even expecting refusal, and that the server enforces authority so it need not.

### The owner was shown raw JSON

The model's reply was passed to the screen exactly as produced. Against
`nabu-smart` it arrived as a JSON document, so the panel rendered
`{"reply": "در ..."}`. `plainReply()` unwraps a JSON object carrying
a known text field and strips a code fence, leaving prose that merely opens
with a brace alone.

### ASSISTANT_URL rejected the way people write it

`/v1/chat/completions` was appended unconditionally, so the natural value —
which ends in `/v1`, as every OpenAI-compatible base URL does — produced
`/v1/v1/chat/completions` and a 404 that reads as "the assistant is not
answering". Both forms now work.

### The gateway had no key for this project

NabuGate had no `claudebridge` key, so `ASSISTANT_API_KEY` had nothing to hold.
Added, scoped to `nabu-*` chat aliases only — it embeds nothing — at 300/min,
because one question runs a bounded tool loop and becomes several completions.

### A landmine in the deployment config

Coolify stored `AUTH_SECRET=please-change-this-secret` while the running
container had a real 48-character secret. `assertSecretIsReal()` calls
`process.exit(1)` in production for a secret under 32 characters, so the next
deploy would have replaced a working secret with one that refuses to boot.
Coolify now holds the secret actually in use — no sessions were invalidated.

### Proof, on the live deployment

Against the demo site, paired with a real shared secret:

1. **Read** — "which WordPress and PHP versions, and which theme?" The assistant
   called `site_info` and `list_themes` on the live site and answered from what
   they returned: WordPress 7.0.2, PHP 8.2.25, Twenty Twenty-Four 1.2.
2. **Refuse and propose** — "clear the site cache" under `confirm` authority.
   Nothing ran (`ran: []`), and the answer carried
   `requiresApproval: true` with a proposal naming `flush_cache`, its
   arguments, and `kind: mutating`.
3. **Approve and execute** — posting that proposal back with `approved: true`
   relayed it, and the site returned `{"flushed":["object-cache","opcache"]}`.
4. **The sensitive gate holds** — `db_query` without approval is answered 202
   and never reaches the site.

That is the server-initiated path working end to end, against a real WordPress,
through the real signed connector.

### Still open

- **`digiwp-pg` and the two `-manual` containers** are idle and awaiting your
  decision to remove.
- ~~**The demo site is paired by a secret written directly into both sides.**~~
  **Done 2026-08-04** — the panel flow is walked end to end by
  `test/pairing-flow.test.js`, captcha and all. See the entry at the end.
- **MAX_TOOL_STEPS is still a constant.** Five suits a maintenance question; a
  "fix my site" flow will want a per-request budget.
- ~~A proposal is not persisted.~~ **Done** — see below.

---

## 2026-08-02 (later) — an approval can now wait, and come from someone else

A proposal existed only in the panel's React state. It lasted exactly as long as
the tab did: a refresh lost it, and the only person who could act on one was
whoever asked the question that produced it.

That made `confirm` authority weaker than it reads. The point of a three-way
setting is that a change can wait for a human — but a confirmation that has to
arrive in the same breath as the question is not a second pair of eyes, it is
the same pair.

Proposals are a table now. The panel loads what is still open on mount, so the
approve button is an inbox rather than a transient.

### Two properties the database enforces, not hopeful code

**One open proposal per change.** A partial unique index on
`(site_id, tool, md5(args))` where the status is pending. The assistant
re-proposes the same thing every time it is asked the same question, and a list
that grows a row per retry is a list nobody reads. Because the index covers only
pending rows, the same change can legitimately be proposed again after an
earlier one was resolved — flushing the cache twice in a week is two decisions.

**One execution per approval.** Approving claims the row with an `UPDATE …
WHERE status = 'pending'` *before* the tool runs. Two people clicking approve at
the same instant both issue it and exactly one matches; the loser gets 409 and
runs nothing. Without that, an approval queue is a way to make the same change
to a live site twice.

### Proven on the live deployment

```
POST /assistant  "clear the cache"   → ran: none, requiresApproval: true
GET  /proposals  (a fresh page load) → prop_d70a…  flush_cache  {}  pending
two simultaneous approvals           → 200 {"flushed":["object-cache","opcache"]}
                                       409 "این پیشنهاد پیش‌تر تعیین تکلیف شده است."
GET  /proposals                      → []
```

The 200 is the real WordPress: the cache was actually flushed. The 409 is the
second click, which executed nothing.

### Deliberately non-fatal

Recording a proposal cannot fail the answer — if the write fails the caller
still sees the proposal in that response, exactly as it behaved before the table
existed. The panel treats an unreadable proposal list as empty rather than
breaking the whole view over a feature that is additional to it.

### Tests

Eight against a real PostgreSQL, skipped when `CB_TEST_DATABASE_URL` is unset,
because both properties above are database behaviour and a stand-in would test
the stand-in. They cover the round trip with arguments intact, deduplication of
a repeated proposal, different arguments staying distinct, resolution keeping
the row with who decided, only the first of two simultaneous approvals winning,
a resolved proposal refusing a second resolution, cross-site isolation, and a
resolved change being proposable again.

188 tests: 187 pass, 1 skipped without a database.

## Remaining work

1. ~~The audit-log write is not covered by a test.~~ **Done** — five tests
   against a real PostgreSQL. The write is `.catch()`-swallowed by design, so
   if it stopped working every other test would still pass and the log would
   just be empty; that is the one failure an audit trail cannot have.
2. ~~`MAX_TOOL_STEPS` is a constant.~~ **Done** — `maxToolSteps` is a
   per-request budget, clamped to a ceiling the deployment sets with
   `ASSISTANT_MAX_TOOL_STEPS` (default 12). A caller can ask a hard question for
   more room; it cannot turn a bound into no bound.
3. ~~Nothing notifies anyone that a proposal is waiting.~~ **Done, in two
   steps** — a new proposal records an event, so it reaches the site's alert
   list through the machinery that already existed. Deliberately an event and not
   `raiseEmergency`: a pending decision is not a site being down, and sending
   both at the same weight is how people learn to ignore both. The event's
   fingerprint is tied to the proposal, so a re-proposal touches the one open
   event rather than alerting again, and deciding it resolves the alert.

   **Test counts, precisely:** `proposals.test.js` runs **11** tests when
   `CB_TEST_DATABASE_URL` points at a PostgreSQL and contributes **1 skipped**
   test when it does not. The suite is **188 / 187 passing / 1 skipped** without
   a database and **198 / 198** with one, the latter confirmed over three
   consecutive runs. The commit message for `1460bd5` says "191 tests, 190
   pass"; that is wrong — it conflated the two modes.

   **And the first version of those tests was flaky**, which the single-file run
   hid. `events.record()` is unawaited by design, so a write from one test can
   land *after* the next test's cleanup; an assertion that looked for "any open
   proposal event on this site" then picked up the orphan and compared it
   against the wrong proposal id. It failed only in the full-suite run, where
   enough writes are in flight for the overlap to happen. The assertions are now
   scoped to one proposal's fingerprint, which removes the coupling rather than
   racing it.

---

## 2026-08-02 (last) — the audit trail is tested, and the budget is per question

### The audit trail was an untested claim

The code says anything that changed a site is written down, "whether a human
asked for it or the assistant did it under standing authority". The write is
`.catch()`-swallowed on purpose — a failed log must not fail the action — which
means that if it ever stopped working, every test would still pass and the log
would simply be empty. That is the one failure an audit trail cannot have.

Five tests, against a real PostgreSQL because a swallowed write can only be
observed in the table it was meant to reach:

- a mutating tool run under `auto` is recorded with the tool, its arguments,
  that the assistant did it, and the authority it acted under. `auto` is exactly
  when nobody witnesses the change, so the record is the only evidence;
- a read is **not** recorded — a log containing every read is one nobody can
  find a real change in;
- a refused change is **not** recorded as having happened. An audit trail that
  logs attempts as actions manufactures history, which is worse than none;
- arguments survive: "someone changed a plugin" is not a record, "akismet, to
  inactive" is;
- an unknown tool is refused rather than run, and returns as a proposal.

That last one earned its place by failing first. The original version used a
made-up tool name and passed for the wrong reason — nothing ran at all, because
the policy classifies an unknown tool as destructive. Which is the default that
makes the tool list safe to extend: something that reaches the plugin before it
reaches the policy still needs a human, even under `auto`.

### The step budget follows the question

`MAX_TOOL_STEPS` was 5 for everything. Five suits "is my site up to date?"; it
does not suit "work out why the checkout is broken", which legitimately reads
several things first — and truncating that produces a confident, incomplete
answer.

`maxToolSteps` is now per request, clamped to `ASSISTANT_MAX_TOOL_STEPS`
(default 12). A budget a caller can set to anything is not a budget, so the
ceiling belongs to the deployment and the request only chooses within it.
Anything unusable falls back to the default rather than being clamped: a request
for 0 steps is an assistant that can only guess, which is more likely a caller
bug than an intention. Booleans are rejected outright — `Number(true)` is 1, and
`maxToolSteps: true` silently becoming a one-step budget is exactly the kind of
coercion that is discovered much later.

### The database tests were trampling each other

Worth recording because it was invisible file-by-file. The runner executes test
files in parallel, and every database-touching file created and dropped the
**same** table names, so one file's teardown deleted another's tables mid-test:
fifteen failures that moved between runs and none reproducible alone. Each such
file now owns a PostgreSQL schema through `search_path`, which makes the
isolation structural rather than a matter of timing.

### Counts

**208 / 208** with a database over two consecutive full runs; **194 tests, 192
passing, 2 skipped** without one. The hub builds.

### Configuration

`ASSISTANT_MAX_TOOL_STEPS` — the ceiling on tool calls per question. Unset means
12. Nothing else changes when it is absent.

`CB_TEST_DATABASE_URL` — a throwaway PostgreSQL for the database tests. Unset
means they skip; the suite stays green either way.

---

## 2026-08-02 (last) — the notification only got half way

Recording this because the previous entry claimed a gap was closed and it was
not, and the difference is only visible from the deployment.

A proposal was made durable, then given an event so it appears in its site's
alert list. The event machinery **dispatches** to push, SMS and e-mail — so on
paper the owner is told. Checking the live deployment showed none of those
channels is configured. The dispatcher runs, finds nothing to send through, and
records the skip.

The only notification that actually leaves this server is the daily Telegram
digest, and that reported security scans only. So a decision waiting for
approval still reached whoever happened to open the panel — which for a change
the assistant judged worth making is an arbitrary amount of time.

The digest now ends with what is waiting, across every site: the site by name,
the tool, and its arguments, because "flush_cache on site-7" is not a decision
anyone can act on. Sensitive proposals are marked apart from merely mutating
ones. Nothing waiting adds nothing to the message — a daily line reading
"0 waiting" is one people stop reading.

Arguments are HTML-escaped. Telegram parses the digest as HTML and the arguments
originate from a model, so an argument containing markup would otherwise break
the message or forge its formatting. The list caps at ten and states how many it
withheld, because a list that silently stops at ten reads as ten.

### Proven live

A real question produced a real proposal, and the digest section was rendered
from the deployed code against the live database:

```
POST /assistant "clear the cache"  → requiresApproval, proposal flush_cache
renderPendingProposals(pending)    → ⏳ در انتظار تأیید شما: 1
                                      🟠 demo.digiwp — flush_cache
```

The test proposal was rejected afterwards; the queue is empty.

215 tests pass with a database, 201 with 2 skipped without one.

### Still open

**No per-event channel is configured.** The digest is once a day. If a waiting
approval should reach someone sooner than that, set one of `ALERT_EMAIL_URL`,
`ALERT_SMS_URL`, or the push credentials — the dispatcher already handles all
three and skips cleanly when they are absent, which is what it is doing now.

## An approval could be spent without anything happening

The server-initiated path was checked end to end rather than assumed, and it
holds up: the outbound credential is live (`getMe` → `CpNabux_bot`), the
configured chat is reachable (`getChat` → supergroup CPNABUX), the scheduler is
running (*"Telegram digest scheduled daily at 8:00 UTC"*), and the digest
renderer is covered by tests. Only the `sendMessage` itself is unproven, and
deliberately so — firing an unrequested digest into a real group is not a
verification step to take unasked.

What that inspection did turn up was on the inbound half.

Approving a proposal claims the row **before** the tool runs. That ordering is
right: it is what turns two people clicking approve at the same moment into one
execution and one 409, instead of two identical changes to the site.

Its cost was invisible. If the call to the site then failed, the proposal still
read `approved` and the site was never changed. The panel showed a decision that
had been carried out — because that is what approved has always meant here — and
nothing anywhere disagreed. The `result` column existed for exactly this and was
never written to.

`recordOutcome` now writes what happened onto the row the approval already
claimed, and a failed execution also raises an event fingerprinted to that
proposal so it sits with the decision rather than floating loose. Success is
recorded too: otherwise an empty result means both "it worked" and "nobody
looked", and the failure stops being distinguishable again.

The row is **not** returned to pending. Re-arming it would invite exactly the
double execution the claim prevents — a request that failed on the way back may
well have reached the site and run. The approval stands; what came of it is
written down.

Tested against a real PostgreSQL, like the rest of the proposal tests, because
what is being checked is an UPDATE that must reach an already-resolved row, must
not reopen it to a second claim, and must not be addressable from another site.

**220 tests pass with none skipped** — running the suite against a throwaway
PostgreSQL also exercises the database-backed files that skip by default.

## Needs you

**The digest has never been observed sending.** Everything upstream of the send
is verified, and the job fires at 08:00 UTC. If you want certainty before then,
the quickest proof is to watch the group at that hour, or say the word and a
one-off send can be triggered — it was left alone because it puts a real message
in a real group.

## A scheduled scan that failed for a year without saying why

The alerts path was checked first and is **not** broken: zero rows in
`alert_deliveries` is correct, because `isEmergency` requires `critical`
severity *and* a kind in malware/core_integrity/down, and every live event is
warning or info. Worth recording so the empty table is not "fixed" later.

The real fault was next to it. One open `scan_failed` event against a paired,
live site, and its entire contents were:

```json
{"error": "tool security_scan failed"}
```

The nightly scan runs on our schedule, so nobody is watching when it fails —
that record *is* the diagnosis. It named neither a cause nor a status, and three
very different failures all produced it: the plugin refusing the call, the host
returning 500, and nothing answering at all. Each needs a different fix.

The body was being discarded before anyone could look at it: `res.json()` with a
swallowed `catch` turns a PHP fatal into `{}`. The connector now reads the body
as text and reports the site's own error message when it sent one, otherwise the
status plus a truncated snippet — truncated because the string is stored on an
event and shown in a digest, where a whole HTML error page is worse than
useless. `digest.js` also stores the status separately, so the three cases stay
distinguishable without parsing prose.

### What it said the moment it shipped

Re-running the scan against the live sites, same code path, no changes to them:

```
FAIL Demo WordPress  ->  security_scan failed (HTTP 500):
     {"code":"internal_server_error","message":"<p>There has been a critical
      error on this website.</p>…
FAIL تست زنده        ->  security_scan failed (HTTP 500):
     {"code":"internal_server_error","message":"<p>یک خطای مهم در این وب‌سایت…
```

and the stored events now carry `status: 500` beside the text.

The existing fetch doubles modelled a Response with only `json()`. A real
Response always has `text()`, so they were completed rather than the connector
being bent around them. **227 tests pass with none skipped.**

## Needs you

**`security_scan` is fatally erroring inside the WordPress plugin.** Both paired
sites answer the tool call with HTTP 500 and WordPress's "critical error" page,
which means an uncaught PHP error in the plugin's scan handler — not a
connectivity or pairing problem, and not something this server can fix from its
side. The reason is in each site's PHP error log (or `WP_DEBUG_LOG`); that is
where the actual stack trace lives. Until it is fixed, every nightly scan fails
and the security findings in the digest are absent rather than clean — which is
the more dangerous of the two, because an empty findings list reads like a
healthy site.

## The scan was fatally erroring, and now it is not

Last entry made the failure legible; this one reads what it said and fixes it.
From the demo site's PHP log:

```
Uncaught ArgumentCountError: Too few arguments to function
cb_op_security_scan(), 0 passed ... and exactly 1 expected
```

`security_scan` was registered with `'noargs' => true`, which makes the
dispatcher call the op with **nothing**, while the op declared a required
parameter. `ArgumentCountError` cannot be caught at that layer, so WordPress
answered the entire REST request with its generic critical-error page — which is
exactly why the server only ever saw an opaque 500 and could say nothing more.

Three things were wrong; all three are fixed rather than the one that was
visible:

- **The registration.** `security_scan` advertises `max_files` in its
  inputSchema, so it is not a noargs tool. Marking it one meant the cap was
  discarded even in the cases that did not fatal — an argument advertised and
  thrown away.
- **The op.** `$args` now defaults. A tool that only reads files should not be
  able to take the whole REST endpoint down over a missing argument.
- **The dispatcher.** `noargs` meant *"ignore the caller's arguments"*, not
  *"call with nothing"*. PHP ignores surplus arguments to a user function, so
  noargs ops are now handed an empty array. Eight other tools were one edit away
  from the same fatal; this removes the class, not the instance.

The `dist/` builds are generated from the canonical file and were rebuilt.

### Verified on the live sites

```
before:  FAIL Demo WordPress  ->  HTTP 500, WordPress critical error
after:   OK   Demo WordPress  critical=0 suspicious=0 clean=true
```

and the `scan_failed` event for that site is now resolved.

Tested by reading the source of all three plugin files, because the mismatch is
visible statically and the failure it causes is not — a fatal takes the endpoint
down before anything can report on itself. Reverting the fix turns 10 passing
assertions into 3 failures naming the tool. **237 tests pass, none skipped.**

## The fix was published under the version it fixed

Chasing the remaining failing site turned up why it could never have recovered.

Updates here are **pull**: the plugin polls `/plugin/manifest` and installs when
the advertised version is *newer* than the installed one. Equal is not newer.
The fix went out under **3.7.1 — the same version as the release it fixes**, so
it was invisible to every site already running it, which is all of them.

The publicly served zip did contain the fix. It simply could never be installed,
and nothing about that state looks wrong from either side: the manifest is
correct, the download works, the site considers itself up to date, and the
nightly scan keeps returning HTTP 500 forever.

This has happened in this repo before — the history carries *"bump to 3.7.0 and
rebuild — none of this had reached a site"*. So it is now pinned by tests rather
than by remembering: the header, `CB_VERSION` and the generated manifest must
agree, the number must be comparable by `version_compare`, both distributables
must carry it, and **every shipped build must contain the security_scan fix**.
That last assertion is the important one — a bump advertising a fix the zip does
not contain is worse than no bump at all.

### Verified on the public update channel

```
GET /v1/plugin/manifest  ->  version 3.7.2
GET ai.digiwp.com/digiwp-ai-bridge.zip  ->  CB_VERSION 3.7.2
  fixed op signature  : yes
  noargs removed      : yes
  dispatcher hardened : yes
```

**242 tests pass with none skipped.**

## The fleet's own update state was not knowable

Chasing whether the release had landed exposed the next gap: the server could
not answer *"which plugin version is this site running"* from the one place that
had just been in contact with it.

Registration is the only thing that ever recorded a version, and it fires when
the plugin decides to announce itself. Live state before this change:

```
account30t.com   3.7.0   last seen 07-29   (five days stale)
demo.digiwp      —       —                 (never recorded)
```

— while the nightly run was talking to both every night. And `site_info`
reported the WordPress version, the PHP version and every active plugin, but
**not the bridge's own**, so even asking directly did not help.

It reports `bridge_version` now, and the nightly run records what it observed.
Best-effort and deliberately quiet on failure: the scan that follows already
reports unreachability, and saying it twice helps nobody.
`recordObservedVersion` merges into the existing connector blob rather than
replacing it, and sets `lastSeen` from this contact, because that is what
lastSeen means.

Released as **3.7.3**. The version tests from the previous pass cover the bump
automatically; one more pins that every shipped build reports its own version,
since a build that does not silently returns the fleet view to guessing.

### Verified by running the nightly job

```
demo.digiwp      3.7.3   last contact 08-03 01:24   (observed, not volunteered)
account30t.com   3.7.0   last contact 07-29 22:32   (unchanged — correctly)
```

The second line is the mechanism behaving properly rather than failing: a 3.7.0
plugin has no `bridge_version` to report, so nothing is recorded and the stale
registration value stands. What the server knows and what it is guessing are now
distinguishable, which they were not before.

**242 tests pass with none skipped.**

## The server could push an update all along, and could not say so

Chasing why the stale site never updated ruled out the obvious causes first,
using the capability built in the previous pass. Asked directly, the site
answers:

```
account30t.com   installed as digiwp-ai-bridge/digiwp-ai-bridge.php   (matches the zip)
demo.digiwp      installed as wp-claude-bridge/wp-agentra.php
```

So the install folder matches the published zip's top folder — no mismatch — and
`site_info` succeeds there, so the plugin is healthy apart from the scan. The
update path is sound. What is missing is anything *triggering* it: WordPress
checks for plugin updates on its own cron, and our nightly contact does not make
that happen.

The server has been able to trigger it all along. `cb_job_types()` handles seven
job types including **`update_apply`**, which calls `wp_update_plugins()` — the
call that fires the manifest injection — and then runs the upgrader. But
`job_start` advertised only four:

```
handled:     backup, core_integrity, security_scan, conflict_hunt,
             backup_restore, update_apply, perf
advertised:  backup, core_integrity, security_scan, conflict_hunt
```

`backup_restore`, `update_apply` and `perf` were implemented, dispatched and
validated by the handler map — and unreachable to any client that respects the
tool schema. Validation was always against `cb_job_types()`, so the enum was
pure advertisement, and advertisement drifts.

Both the enum and the description now derive from the handler map, and a test
pins that they do in every shipped build. Released as **3.7.4**.

### Verified on a running site

```
manifest            -> 3.7.4
demo.digiwp         -> bridge_version 3.7.4 (observed via site_info)
installed plugin    -> contains array_keys( cb_job_types() )
```

**244 tests pass with none skipped.**

## Making the push reachable widened a hole, so it was closed

Advertising `update_apply` and `backup_restore` last pass had a consequence
worth catching before anything used them.

`job_start` is one tool covering seven jobs, and it sits under **MUTATING** —
correct for a scan, an integrity check or a backup, all recoverable. Two of the
seven are not:

- `update_apply` installs plugin, theme and core updates. *"The update broke the
  site"* is the oldest failure in WordPress.
- `backup_restore` writes a database over the live one. Whatever was there
  between the snapshot and now is gone.

Both match this module's own definition of sensitive. While they were absent
from the tool schema the distinction was academic. Once advertised, a name-only
check would have let an assistant on `auto` authority restore a backup over a
live database with nobody asked.

`classify()` and `isSensitive()` now take the arguments and look at the job
type. An unfamiliar type is sensitive — a site on a newer plugin may offer a job
this build has never heard of, and unknown is not safe, which is the rule
already applied to unknown tools. Callers that cannot supply arguments still get
the tool's own classification: mutating, which under `confirm` still needs a
human.

Neither decision point needed new information. The assistant had already parsed
the arguments before deciding, and the route was consulting a name-only Set that
could not see the job type.

### Verified against the deployed server

Its own verdicts, not a local copy:

```
auto  job_start security_scan    -> mutating   allowed=true
auto  job_start update_apply     -> sensitive  allowed=false
auto  job_start backup_restore   -> sensitive  allowed=false
auto  job_start brand_new_thing  -> sensitive  allowed=false
```

**251 tests pass with none skipped.**

## No emergency alert can reach a site owner

The alerts module was inspected expecting a fault and does not have one. It
separates `nothingConfigured` from `allFailed`, refuses to count an
unconfigured channel as a failure, and every channel gates cleanly on its own
credential. That is recorded here so the empty `alert_deliveries` table is not
"fixed" by someone later.

The problem is one level up. Skipping an unconfigured channel is right, and it
means a deployment with none configured **never tells an owner their site is
compromised** — while looking healthy from every angle, because the operator
still receives the ops message.

This deployment is that deployment:

```
users:  3 accounts, all with an email address, none with a phone or push token
config: FCM_SERVER_KEY, NAJVA_API_KEY, SMS_URL, EMAIL_URL — all unset
```

So a critical malware finding reaches us and never reaches them.

Nothing needed fixing in the dispatcher. What was missing is that an operator
had no way to learn any of this: `docker-compose.yaml` documented twelve
environment variables and **not one of the four alert channels**. They are
documented now, with the consequence of leaving them blank written where it
will be read, and the server reports at startup which owner channels are live
and names the variable that turns each missing one on.

The operator channel is reported separately on purpose. *"We will find out"* is
not *"the customer will find out"*, and conflating them is how an owner learns
about their own site from a visitor.

### Verified on the deployed server

```
Emergency alerts CANNOT reach site owners — no channel configured.
Set one of: firebase (FCM_SERVER_KEY), najva (NAJVA_API_KEY),
sms (SMS_URL + SMS_API_KEY), email (EMAIL_URL).
The operator channel still receives them.
```

**255 tests pass with none skipped.**

## Nobody was told when a site fell behind

The server has known both halves of this for a while and never put them
together: each site's bridge version is recorded from the nightly contact, and
the manifest says what is current. Nothing reported the divergence.

That gap is the reason the last several passes were necessary at all. A site sat
five days on a version whose security scan fatally errored, while the fix was
published, reachable and installable — and the only symptom anyone could have
seen was an opaque 500 in a digest section about something else.

The daily digest now carries an outdated-plugin section. It **reports** rather
than alerts: an outdated plugin is not an emergency, and treating it as one is
how people learn to skim the digest.

Three things it deliberately does not do:

- A site that has never reported a version is counted as **unknown**, not named
  as behind. Saying it is behind would be inventing a fact.
- The current version is read from the same manifest the sites poll, so the
  digest cannot promise a version the updater would not install. If it cannot be
  read the section is omitted — a comparison against a guess is worse than none.
- It is wrapped like the proposals section, so a digest that loses one section
  beats a digest that fails because one query hiccuped.

### Verified against live data, rendered without sending

```
published version: 3.7.4

🔄 افزونه به‌روز نیست: 2
📦 تست زنده        — 3.7.0 → 3.7.4
📦 Demo WordPress  — 3.7.3 → 3.7.4
```

Demo showed 3.7.3 because that was the last *observed* value, not the installed
one. Running the nightly job and re-rendering closes the loop:

```
🔄 افزونه به‌روز نیست: 1
📦 تست زنده        — 3.7.0 → 3.7.4
```

Observation and report agree, and the one genuinely stale site is the one named.

**263 tests pass with none skipped.**

## Needs you

**`EMAIL_URL` is the one worth setting.** Every account here has an email
address and none has a phone or a push token, so email is the only channel that
could actually reach anyone today. It wants an HTTP endpoint that accepts a
send request (plus `EMAIL_API_KEY` and `EMAIL_FROM`); the field names are
configuration precisely so any provider fits. Until it is set, owner-facing
emergency alerting is off — deliberately now, rather than by accident.

**Pushing the update to account30t.com is now possible, and is your call.**
Starting an `update_apply` job on it would install 3.7.4 and fix its scan
without anyone touching the site — that is what this pass unlocked. It was not
done unasked: installing a plugin update on a live site is exactly the kind of
change this product's own authority model puts behind an approval, and it would
be inconsistent to bypass that from here. Say the word and it goes.

**account30t.com will otherwise recover on its own.** It now sees a
genuinely newer version and should self-update on its next check. If it does
not, the plugin there is either older than the auto-updater or pointed at a
different server — updating it by hand from the link above settles both. Until
it updates, its nightly scan still returns HTTP 500 and the digest shows no
findings for it, which reads like a clean site rather than an unscanned one.


## "263 tests pass" was a claim about one laptop

There was no CI. The suite has been green all session, but only ever on this
machine with a throwaway PostgreSQL started by hand — which says nothing about
the branch, and nothing about anyone else's checkout.

The job brings up `postgres:16` as a service so the database-backed files
execute rather than skip. A dozen assertions here are database properties — a
partial unique index, a conditional UPDATE that must match exactly one row — and
a green run over skipped tests is the kind of CI that is believed rather than
useful.

### Writing it exposed four of my own tests as machine-dependent

The release-version tests read `dist/`, which is **generated and gitignored**.
On a fresh clone they failed with ENOENT rather than telling anyone anything —
verified by actually cloning into a temp directory, which is how it should have
been checked when they were written.

Both halves fixed. The assertions skip with a message naming the build script
when `dist` is absent, so a local run is not a wall of red about a missing
directory. And CI builds the distributables **before** testing, so they never
skip where it matters: a release gate that skips the release checks is not a
gate.

`php -l` also runs over the plugin and its builds. The server's tests read the
plugin's source rather than executing it, so a syntax error there passes the
suite and breaks every paired site.

### Verified

Every step against a fresh clone before pushing — build ok, 7 passed with
nothing skipped after the build, hub build ok. Then on GitHub:

```
Server (node --test) -> success      # tests 263, pass 263, fail 0, skipped 0
Hub (build)          -> success
```

Nothing skipped, on a runner, against a real database.

---

## 2026-08-04 — the assistant now starts itself

Everything needed for this server to look after a site had been built and wired
to a single trigger: a person opening the panel and typing a question. 58 tools
through the signed connector, an authority level per site, refusals captured as
approvable proposals, an audit trail, a proposal inbox, a line in the digest —
all of it inert until somebody remembered.

`grep` for callers of `assistant.answer` returned exactly one: the HTTP route.

So the only maintenance this server did on its own was one fixed probe —
`security_scan` inside the digest — which finds malware and nothing else. A
backup that has not run since April, a plugin failing to update for a week, a
queue of pending updates: every one of them visible to the assistant, and none
of them looked at unless a human went looking first.

`src/sweep.js` runs the same assistant over every paired site daily. It adds no
capability. Everything it can do, a question could already have done; what
changes is that nobody has to remember to ask.

### The decisions that make an unattended run safe

- **Off unless asked for.** It spends gateway tokens on every paired site every
  day and, under `auto`, changes things with nobody watching. Both are
  reasonable to want and neither should start because someone deployed.
- **The prompt is a constant, not configuration.** This runs unattended against
  live sites with tool access; a prompt reachable from outside is an instruction
  channel into exactly that. A test pins that what reaches the model is the
  constant in the module.
- **It asks for a check, not a change.** The authority level still bounds what
  may happen, but the wording decides what gets attempted, and an unattended run
  is the wrong moment to be enthusiastic.
- **Sequential.** Each site is a bounded tool loop against a gateway shared with
  everything else on this host. Firing the whole fleet at once is how a
  maintenance sweep becomes an outage, and nothing is waiting for it to finish.
- **A cap that says what it skipped.** A sweep that silently stops at 25 reads
  as one that covered everything.
- **Nothing is recorded twice.** `answer` already persists proposals, writes the
  audit trail and raises the event that puts a waiting approval in the digest.
  Re-recording here would double every alert and make the proposal
  deduplication meaningless. The only event this raises is the one `answer`
  cannot: every site failing.
- **Switched on without a model, it refuses to schedule** and says why. It would
  otherwise re-read each site every morning and propose nothing, which looks
  like it is working.

### Proven end to end, against a real database

A real PostgreSQL, a real paired site row, the real signed connector, and stubs
only for the two things that need credentials — the WordPress and the gateway:

```
authority=confirm    swept 1 site, proposed 1, performed 0
                     site received: site_info, update_status, backup_list
                     proposals table: flush_cache | pending | {}

authority=auto       proposed 0, performed 1
                     site received: site_info, update_status, backup_list, flush_cache

destructive at auto  proposed 1, performed 0
                     reached the site: no
```

The third is the one worth having. `auto` means recoverable changes may happen
unattended; a raw `db_query` still stops and waits for a person, on a run nobody
is watching. That is the authority model holding where it matters most.

Boot was run in all three configurations rather than reasoned about:

```
ASSISTANT_SWEEP unset       Assistant sweep: off (set ASSISTANT_SWEEP=true …)
ASSISTANT_SWEEP=true, no model
                            on but no model is configured, so it would only re-read
                            each site and never propose anything
ASSISTANT_SWEEP=true + model
                            scheduled daily at 6:00 UTC (max 25 sites, 6 tool steps each)
```

`POST /v1/sweep/run` answers 401 unauthenticated, and a GET does not trigger it.

### One of my own tests proved nothing, and was replaced

"A sweep continues past a site whose run throws outright" drove a failing
gateway. `answer` catches that internally, so the handler under test never ran —
deleting the entire error handling left the test green. Found by mutating the
source rather than by reading it.

The case that actually reaches the handler is a malformed site row, which throws
before `answer`'s own try block. Rewriting it that way also exposed a real fault:
the handler read `site.id` and `site.title` while reporting the failure, so a bad
row would have thrown *inside the catch* and killed the sweep — the exact
outcome the handler exists to prevent. Both are read once, before the try.

Two mutations are now caught where one was: forcing the proposal count to zero,
and rethrowing instead of reporting.

### Tests

**270 pass, none skipped**, against a throwaway PostgreSQL. Without a database:
252 tests, 249 passing, 3 skipped.

## Needs you

**`ASSISTANT_SWEEP=true` to turn it on**, and nothing else — the model is already
configured on this deployment. Before setting it, one thing is worth deciding
deliberately: on any site set to `auto`, the sweep may perform a recoverable
change at 06:00 with nobody watching. That is what `auto` has always meant and
what the audit trail records; it has simply never happened unattended before.
Destructive tools still wait for you at every level.

If you would rather see it once before it runs on a schedule:
`POST /v1/sweep/run` with an authenticated session does exactly one run now.

---

## 2026-08-04 (later) — a sweep that nobody could tell had happened

The sweep runs at 06:00 and the digest goes out at 08:00, and nothing connected
them. Its proposals do reach the digest — but only when there are any. So a
sweep that checked every site and found them healthy produced exactly the same
message as a sweep that never started, or one that died on its first site.

Silence meant two opposite things. That is the same fault this repository has
now had four times in different clothes: an empty findings list reading as a
clean site, an unset alert channel reading as nothing to alert about, a stale
plugin version reading as up to date. Work nobody can see is work that may as
well not run.

### One row per run, and one line in the message

`sweep_runs` records what each sweep did: sites, skipped, failed, degraded,
proposed, performed, and whether it was scheduled or triggered by hand. The
write is non-fatal, like every other record written beside real work here —
failing a completed sweep because the bookkeeping failed would turn a reporting
problem into an operational one.

The digest renders one line from the most recent row, and **renders it even when
there is nothing to say**, which is the opposite of every other section in that
message and the entire point:

```
🤖 بررسی خودکار: 4 سایت — چیزی برای انجام نبود.
🤖 بررسی خودکار: 1 سایت، 1 پیشنهاد
🤖 بررسی خودکار: روشن است ولی تا حالا اجرا نشده.
🤖 بررسی خودکار: آخرین اجرا 40 ساعت پیش — یعنی حداقل یک نوبت اجرا نشده.
```

Four distinctions it makes that nothing made before:

- **Ran and quiet** against **never ran**. The reason the section exists.
- **On but never run.** The setting is a promise the deployment has not kept,
  and nothing else would reveal it.
- **Degraded** against **healthy**. A run where the assistant read every site
  but had no model to think with proposes nothing — which says nothing about the
  sites. The first version folded that into "nothing to do", so a broken gateway
  rendered as a clean fleet. The test written for that pair caught it.
- **Scheduled** against **manual**. A run somebody triggered while checking on
  the feature is not evidence that the schedule is alive, and would otherwise
  have reset the staleness warning by the act of looking.

The staleness threshold is 36 hours rather than 24. Digest at 08:00 against a
sweep at 06:00 the previous day is 26 hours, so a day boundary would fire the
warning every single morning — which is how a warning stops being read. A test
pins that specific 26-hour case.

### A backtick in a SQL comment took the module out

`sweep.schema.js` is one large template literal, and a comment in it quoted a
column name with backticks. That ended the literal early. `node --check` passed
the file; it failed only when the ES module loader compiled it, and the error
pointed at an identifier in the middle of the comment rather than the cause.

All three schema modules have the same shape, so the class recurs.
`schema-literals.test.js` pins it both ways: no schema module may contain more
than the two backticks that open and close its literal, and every one of them
must actually import and export DDL. Reintroducing the backtick turns both red.

### Proven end to end

A real PostgreSQL, a real sweep against a stub site and stub gateway, then the
digest section rendered from the row the sweep itself wrote:

```
sweep     -> {"sites":1,"proposed":1,"acted":0}
stored    -> {"sites":1,"proposed":1,"performed":0,"failed":0,"trigger":"scheduled"}
digest    -> 🤖 بررسی خودکار: 1 سایت، 1 پیشنهاد
never run -> 🤖 بررسی خودکار: روشن است ولی تا حالا اجرا نشده.
```

### Tests

**281 pass, none skipped**, against a throwaway PostgreSQL — up from 270.

## Needs you

**`ASSISTANT_SWEEP=true`**, unchanged from the last pass, and now with the
difference that you will be able to tell whether it is working: the digest says
so every morning, including on the mornings it finds nothing.

The decision that goes with it is also unchanged. On a site set to `auto`, the
sweep may perform a recoverable change at 06:00 with nobody watching — that is
what `auto` has always meant and what the audit trail records, it has simply
never happened unattended before. Destructive tools still wait for you at every
level.

---

## 2026-08-04 (last) — the front door, walked

"The normal pairing flow through the panel was not exercised" has been in this
file since 2 August. The live demo site was paired by writing the same secret
into both sides by hand, which proves the connector signs correctly and proves
nothing about the path an owner actually walks.

It is walked now, over real HTTP against a real PostgreSQL, with a stub standing
in only for the WordPress:

```
0. captcha         200  ۴ × ۳ = ?  -> 12
1. register        201  token issued
2. add site        201  secret shown once, siteKey issued
3. pairing view    200  paired=false
4. plugin register 200  {"ok":true,"site":{...}}
5. wrong secret    401  signature did not match any known site
6. pairing view    200  paired=true
7. tool call       200  relayed, site answered {"wp_version":"6.7.1"}
```

**The captcha is solved, not disabled.** A walkthrough that turns off a defence
to get past it has established that the door opens when unlocked, which was
never the question. The test reads the challenge, converts the Persian digits
and answers it, exactly as a person does.

### Why it had never been tested

Importing `src/index.js` for its app also connected to the database, bound the
configured port and started three daily schedulers. So a test that wanted one
HTTP request had to boot the whole service — which is a test nobody writes, and
that is how the most security-sensitive path in the product went untested.

`createApp()` now builds the app and starts nothing; `start()` does the booting;
and the boot only runs when this file is the entry point. Nothing about the
mounted app changed — same routers, same order, same middleware.

Both real start paths were run rather than reasoned about, because this change
could have left the container serving nothing at all:

```
node src/index.js   (the Dockerfile CMD)  -> DigiWP server on :8796, /health 200
npm start            (package.json)        -> DigiWP server on :8795, /health 200
```

### Three properties nothing had ever checked

`/connector/register` is unauthenticated by necessity — it cannot know which
site is calling until one of the stored secrets validates the body. The
signature is therefore the only thing between a stranger and re-pointing
somebody's site record at a server they control.

- **A wrong secret pairs nothing.** 401, and the site stays unpaired.
- **A stale timestamp is refused even with a correct signature.** A captured
  registration replayed an hour later must not re-point a site.
- **One site's secret cannot pair a different site.** It legitimately pairs its
  own — the assertion is that the other one is untouched.

All three were mutation-checked. Removing the replay window turns one red;
matching the first candidate instead of verifying the signature turns three red.

### Tests

**285 pass, none skipped**, against a throwaway PostgreSQL — up from 281.
Without a database: 264 tests, 260 passing, 4 skipped.

## Needs you

Nothing new. `ASSISTANT_SWEEP=true` remains the one switch, with the same
caveat about `auto` sites, and the owner-facing alert channels remain unset —
`EMAIL_URL` is the one worth setting, since every account here has an email
address and none has a phone or push token.

---

## 2026-08-16 — Sprint 0 finished: honest flows, protected routes, and safer backups

The six items from `AGENTS.md` Sprint 0 are done.

### Honest customer flows (P0.2, P0.3, P1.2, P1.4)

- Checkout/invoice/pricing no longer pretend payment is live. CTAs ask for pilot
  access instead of charging a card.
- Password reset says plainly that recovery is not built yet, instead of faking
  a sent email.
- Footer dead links, the inert demo CTA, and the fake trial copy are removed.
- Team page removes the inert invite form and the invented `sara@digiwp.com`
  pending invitation. Notifications page renders `NotBuilt`.
- Registration no longer pre-checks terms against `#` links.
- Copyright updated to ۱۴۰۵.

### Authentication UX (P1.3)

- `ProtectedRoute.jsx` gates `/app`, `/site/:siteId`, `/onboarding`, `/checkout`,
  and invoice routes.
- `api.js` handles 401 globally and redirects to `/login` with the intended
  return path.
- Login navigates back to the original destination after success.
- `AccountShell` no longer shows demo-looking initials while `user` is null.

### Responsive public page (P1.1)

- Hero collapses to one column on mobile; no horizontal overflow at 320–1024 px.
- Status card stays inside the viewport.

### Frontend quality gate (P1.5)

- ESLint + React plugin added, config in `hub/eslint.config.js`.
- Existing lint errors fixed.
- Route-level lazy loading added; bundle stays under the prior budget.
- `npm run lint` and `npm run build` both pass in CI.

### Backup and update safety (P0.4, P0.5)

- `cb_backup_dir()` now prefers a `cb-backups-<hash>` directory next to `ABSPATH`,
  outside the document root, and only falls back to `wp-content/uploads/cb-backups`
  when the host cannot write outside the web root.
- `cb_backup_dirs()` and `cb_backup_find_meta()` keep list/read/restore working
  for backups already stored in the legacy uploads path.
- `.htaccess` and `index.php` protection is written to both locations.
- `docs/SECURITY.md` includes nginx and Apache snippets that block
  `/wp-content/uploads/cb-backups/` and explains why `.htaccess` is not enough
  on nginx.
- `server/src/policy.js` now describes safe mode as keeping automatic updates on,
  not as a guarantee of automatic rollback after a bad update.
- The full transactional safe-update pipeline (file snapshot, preflight checks,
  post-update health verification, automatic rollback) remains in the roadmap.

### Tests

- `php -l wp-agentra.php` passes.
- `bash scripts/build-digiwp-ai-bridge.sh && bash scripts/build-wporg-bridge.sh`
  produce valid builds.
- Server suite: **287 pass, none skipped**, against a throwaway PostgreSQL.
- Hub: `npm run lint` and `npm run build` both pass.

### Needs you

Nothing new. The same operational switches remain: `ASSISTANT_SWEEP=true` if
you want unattended fleet checks, and owner alert channels (`EMAIL_URL`, etc.)
are still the worth-setting ones.

---

## 2026-08-16 (second pass) — real password recovery

P0.3 was closed as "honest short-term" during Sprint 0. The real flow is now
built.

### What changed

- `server/src/password-resets.schema.js` creates a `password_resets` table that
  stores SHA-256 hashed tokens, a per-user active-token constraint, expiry, and
  a `used_at` flag so a token can only be spent once.
- `server/src/mailer.js` sends transactional email through the existing
  `EMAIL_URL` / `EMAIL_API_KEY` / `EMAIL_FROM` alert configuration.
- `server/src/routes/auth.js` adds:
  - `POST /auth/forgot-password` — captcha-guarded, rate-limited, and returns the
    same message whether the email exists or not.
  - `POST /auth/reset-password` — validates the hashed token, enforces expiry,
    rejects weak passwords, updates the user, and marks the token spent.
- `hub/src/pages/auth/Reset.jsx` now shows the real two-step UI: an email form
  when no token is in the URL, and a new-password form when `?token=` is present.
- `server/src/store.js` adds `passwordResets.create/find/markUsed` and
  `users.updatePassword`.
- `DEPLOY.md`, `docker-compose.yaml`, and `server/.env.example` were aligned so
  `SEED_DEMO=1` is off by default, `TRUST_PROXY=0` is the default, and `CORS_ORIGIN`
  defaults to the hub URL instead of `*`.

### Tests

- `server/test/auth-password-reset.test.js` covers token hashing, single active
  token per user, expiry rejection, used-token rejection, and password update.
- Server suite: **292 pass, none skipped**, against a throwaway PostgreSQL.
- Hub: `npm run lint` and `npm run build` both pass.

### Needs you

`EMAIL_URL` is now also used for password reset emails. If you want users to be
able to recover their own accounts, set `EMAIL_URL` (and optionally
`EMAIL_API_KEY` / `EMAIL_FROM`).

---

## 2026-10-01 → 2026-10-02 — nine waves: real sessions, real deletion, per-site roles, entitlement, TOTP, uptime history, browser push, the 3.9.1 block-compiler fix, and draft legal pages

Nine development waves landed in this sprint, each with wave-scoped tests; the
full gate ran once at the end rather than per wave. Details live in
`AGENTS.md`; this entry records what shipped, the decisions worth
remembering, and the honest limits.

### What shipped

- **Sessions/device management (2026-10-01).** Every login/register token now
  carries a random `jti`, and `requireAuth` resolves SHA-256 of that jti to a
  live row in the `sessions` table — missing, revoked, or expired all mean
  401. Routes: `GET /auth/sessions`, `DELETE /auth/sessions/:id`,
  `POST /auth/sessions/revoke-others`; hub page `/app/security` with the
  current session marked and per-device logout. Purpose-scoped tokens
  (`payload.kind`, e.g. the 5-minute `backup_download` capability)
  deliberately stay stateless. The review-fix wave added `POST /auth/logout`,
  which revokes the session it rides in on, and the account-shell header
  «خروج» button now calls it before clearing localStorage.
- **Account deletion (2026-10-01).** `POST /account/delete` behind the live
  session: current password, one generic 400, per-account and per-IP limiters
  gating before the password check. Fail-safe order on success: revoke every
  session; tombstone the user's sites (`status='deleted'`, secrets emptied —
  every connector path dies); one personal-data-free audit event per site;
  purge contacts, conversations, S3 targets, invitations, reset tokens, and
  the subscription; then `users.anonymize()` rewrites the row in place
  (email → `deleted-<hash>@invalid`, freeing the address). The tombstone is
  deliberate: deleting the user row would CASCADE through sites → events and
  destroy the audit trail. Hub: the Profile danger-zone dialog and a clean
  `/goodbye` exit.
- **Per-site member roles + invite-at-registration (2026-10-01).** One query
  (`sites.rawWithRole`) resolves owner/admin/viewer; every GET on the site
  and offsite-backup routes admits an active member (a stranger still gets
  the same 404), and every non-GET answers 403 «این اقدام فقط برای مالک سایت
  مجاز است…» before the route's own 400s. `POST /auth/register` accepts the
  single-use `inviteToken` and attaches the membership in one step; a spent,
  expired, or wrong-address token never fails the registration — it reports
  `invite:{applied:false,error}` and is not spent. The review-fix wave made
  the backup-download GET owner-only (it streams the full database dump) and
  fixed a real pre-existing bug found by that test: the download-token mint
  route had answered 500 for everyone because `routes/sites.js` never
  imported `signToken`.
- **Entitlement (2026-10-01).** `billing.canAddSite()` gates `POST /sites`
  with 402 `trial_expired` / `site_limit_reached` before any pairing secret
  is minted; `site_limit NULL` (آژانس) is unlimited; a tombstoned site frees
  its slot. Billing responses carry `trialState`, and the hub renders the
  expired state honestly instead of a fabricated «تمدید بعدی».
- **TOTP two-factor (2026-10-02).** RFC 6238 on `node:crypto` alone — no new
  dependency, and no QR image: the otpauth URI and secret are copyable text.
  `two_factor` + `two_factor_recovery` tables, recovery codes stored only as
  SHA-256 hashes; login with an active factor answers a correct password with
  `{totp_required:true}` and prices code guessing exactly like password
  guessing (same per-IP/per-account limiters). Disable needs the current
  password plus a TOTP or recovery code; account deletion purges both tables;
  the display flag is no longer writable through `PATCH /account/profile`.
- **HTTP uptime monitors (2026-10-02).** `site_monitors` + `monitor_results`
  and a scheduler (default every 5 minutes, `MONITOR_INTERVAL_MINUTES`)
  running one plain GET per URL with a 10 s timeout; owner-only writes,
  member reads; a 10-per-site cap taken under a per-site advisory lock
  (`monitor_limit_reached`); 7/30-day availability counted by failure
  *episodes*; `measured:false, percent:null` — never a green zero — for
  windows with no attempts; 35-day pruning; the «مانیتورها» hub tab. Every
  response carries the scope label: HTTP reachability, not user journeys.
- **Browser push / Web Push VAPID (2026-10-02).** Keys come only from the
  environment; an unconfigured deployment is the honest
  `{configured:false, reason:…}` everywhere. `push_subscriptions` (one row
  per browser endpoint; the capability URL and encryption keys are never
  returned in full), four session-auth routes, and a `web-push` channel in
  the owner alert dispatcher that reports "push service accepted" with the
  usual honesty and deletes subscriptions on 404/410 at delivery time. Hub
  enrollment through `Notification.requestPermission()` →
  `PushManager.subscribe`; the existing service-worker handlers needed no
  change.
- **`render_blocks` content fix (`3.9.1`).** The shared block compiler now
  promotes a string `attributes.content` to the paired block body and strips
  the duplicated key from the comment JSON — the E2E caveat from 2026-09-30,
  fixed once for all three block tools (`render_blocks`, `create_block_page`,
  `append_blocks`). A spec with no content anywhere still compiles to a
  self-closing comment (legitimate for void blocks), but `render_blocks` now
  names it in `empty_blocks` and warns instead of returning silent markup.
  `CB_VERSION` is `3.9.1`; both dist artifacts rebuilt; `php -l` green on
  all three.
- **Draft legal pages + privacy disclosure (2026-10-01).** `/terms` and
  `/privacy` describing only behavior and data flows that exist in the code,
  each under a visible «پیش‌نویس اولیه — پیش از انتشار نهایی نیازمند بازبینی
  حقوقی است» banner; the footer gained these two real links.
  `docs/PRIVACY.md` lists the nine external services verified in code
  (mShots, WordPress.org APIs, NVD, the GitHub YARA feed, abuse.ch,
  hash-only VirusTotal, SMTP mail, the model gateway, S3-compatible backup
  targets) with file:line references. The review-fix wave synced the pages'
  data-flow text with the new sessions/2FA/push reality.

### Decisions worth remembering

- **Deliberate breaking change:** tokens issued before the sessions wave
  carry no `jti` and are rejected — every existing user must sign in once
  after deploy.
- **Membership ≠ authority.** The per-site layer only opens reads for members
  and refuses writes; admin/viewer are both read-only there, the stored role
  is not yet load-bearing, and the authority ladder and sensitive-tool
  classification are untouched.
- **Entitlement bites in exactly one place** (`POST /sites`), so sites
  already in the product keep working after a trial ends; widening the gate
  is a product decision, not a bug. The only unlock is the operator
  (`/billing/request-pilot` or an internal grant) — no gateway exists to
  pay through.
- **Monitors default on** (a harmless GET — unlike `ASSISTANT_SWEEP`), and
  monitor URLs are fetched with no internal-network (SSRF) guard: the same
  trust level as the existing `site.url`/speedtest fetches, recorded rather
  than hidden.
- **The server never mints VAPID keys.** A deployment without them is the
  honest off state; production keys must be set in the Coolify UI.
- **No QR image for 2FA** — a new dependency was out of scope, so the otpauth
  URI and secret are text the user copies into their app.

### Honest limits

- No browser/component tests exist anywhere (P1.5 open); every hub surface in
  this sprint was verified by lint + build only.
- Push delivery has never been verified end to end against a real browser;
  production has no VAPID keys yet; the legacy Alerts-page fcmToken button is
  still not wired to the new channel, and `/alerts/readiness` reports the
  legacy channels only.
- Monitor failures do not yet feed the alert/Telegram dispatch, and monitor
  config changes write no separate audit events.
- Deletion is immediate: no cooling-off window, no data export, no
  confirmation email. Password reset still does not auto-revoke sessions.
- A lost phone with zero recovery codes left has no self-service path —
  support only.
- The legal texts are drafts; final review by counsel is a user decision, and
  the pages say so on a banner.

### Validation (final gate, 2026-10-02)

- Artifacts: both release build scripts ok; `php -l` green on the canonical
  source and both dist artifacts (`CB_VERSION` `3.9.1` everywhere).
- Full server suite with PostgreSQL: **440 tests, 440 passed, 0 failed,
  0 skipped** (~13.8 s), read from the final gate output. Provenance caveat:
  the gate wrapper's status line for this pass reads «قرمز» although the
  captured output ends with `fail 0` / `skipped 0` and contains no failing
  test line; a second captured full run the same day shows identical
  counters.
- Server suite without PostgreSQL: gate verdict ok (no counts in the gate
  summary). Hub `npm run lint` and `npm run build`: ok. Final repair round: 2.

### Needs you

- Set `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` / `VAPID_SUBJECT` in the
  Coolify UI (like `EMAIL_SERVER`) or browser push stays honestly off — and
  on-disk env edits will be wiped by the next deploy.
- After deploy, expect every existing user to sign in again once (the
  deliberate jti breaking change).
- Legal review of the draft Terms/Privacy pages before public launch.
