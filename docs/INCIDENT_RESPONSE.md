# DigiWP Incident Response

This is a host-managed recovery feature, independent of the potentially
compromised WordPress PHP process. It is intentionally disabled for destructive
recovery until a hosting administrator verifies the deployment and enrolls an
explicit dedicated WordPress container/database pair.

## Evidence collection

The root-owned collector reads Traefik JSON access logs and rotated gzip files,
deduplicates them by fingerprint, and keeps security-relevant request metadata
(path without query values, method, status, timestamp, observed peer IP). It
also records changes to monitored executable and configuration files, including
old/new SHA-256 values. Initial baselines are not labelled as malicious events.

The collector runs every minute; file baselines are refreshed on a five-minute
target. The current UTC hour remains searchable in private SQLite; completed
hours move into private gzip JSONL chunks, indexed by site and time. Each chunk
is read back and SHA-256 checked before the corresponding SQLite rows are removed
in the same transaction as the index insert. Replayed rotated logs are
deduplicated against the archive. Retention is 90 days (rounded to UTC hours);
there is no count-based deletion of in-retention records. Queries search both
hot records and archived chunks, and damaged archives fail visibly. SQLite
unused pages are reclaimed periodically when there is adequate free disk space.
The file baseline remains indexed in SQLite. Local evidence is not immune to a host-root
compromise. Backups to independent immutable storage and audited storage limits
are a further deployment requirement. The access peer may be a reverse proxy.
The collector does not preserve arbitrary request bodies, raw cookies, passwords
or query values. It cannot reconstruct expired historical logs.

## Emergency flow

In Rescue, the owner-only "I've been hacked" button uses a pinned site ID and
hostname, a private-network agent and operator-provisioned authentication.
No host, shell command, file path, package source or credential is accepted
from the browser. Unenrolled sites are reported as unsupported.

1. Validate a dedicated container and webroot; disable its restart policy and
   stop it. Do not execute the potentially infected PHP. A stopped container is
   not proof of CDN-cache invalidation or host-level compromise containment.
2. Preserve the entire webroot and a database dump including triggers, routines,
   and events. Check free disk space, archive readability, dump completion and
   file digests. These are evidence/rollback artifacts; they are NOT a
   demonstrated successful restoration.
3. Inventory WordPress, every plugin and theme. Download core from the official
   origin and verify the release against the official checksum manifest. The
   initial supported locale is en_US. Download exact versions of official
   packages and verify package identity, safe archive entries and the unpacked
   bytes; use published plugin checksums when available.
4. Replace directories wholesale rather than merging, preserving old files
   outside the webroot. For private plugins/themes, an administrator must
   provision a trusted local archive, ownership and expected digest. An unknown
   or unavailable package remains an explicit blocker.
5. Scan remaining code and other files for known SHA-256 indicators and suspicious
   constructs. Exact known files are preserved outside the webroot before
   removal. Heuristic findings, unverified configuration and oversized files
   remain for review. User media and custom content are preserved.
6. Audit the database dump for embedded code and SEO indicators, binary hex
   literals, executable SQL objects, administrator accounts and table coverage.
   This is detection, not an automatic deletion of user accounts or arbitrary
   data. Database findings must be reviewed and cleaned safely, with evidence.
7. Correlate candidate file times with retained access events. Never attribute an
   attacker, plugin, credential or source IP based on coincidence alone.
8. Recheck the core and package files. Stop in awaiting-review state, still
   offline. Independently patch the initial vulnerability, verify privileged
   accounts, rotate credentials/sessions, resolve database and custom-code
   findings, and run isolated application tests before a host administrator
   restores service. Automatic reopening is deliberately not implemented.

The exact installed versions are used for compatibility, not as evidence of
security. Vulnerability remediation and credential rotation are separate gates.
The agent currently supports dedicated Docker-hosted WordPress installations;
shared hosting needs its own verified host-level isolation adapter.

## Deployment

Install the agent and collector outside WordPress and the public document root.
Use a private configuration file owned by root (0600) and a 0700 state directory.
The agent binds only to an explicitly configured private IP. Its client
configuration on the DigiWP server pins each exact database site ID to its
canonical hostname, and authenticates with a locally provisioned long token.
Store neither configuration in source control. The server refuses unknown or
mismatching sites. Deploy the client configuration as a private file at
/app/incident-agent.json or via DIGIWP_INCIDENT_CONFIG.

The installer reads an operator-provisioned private config; recovery_enabled defaults to false. Do not enable recovery until an isolated end-to-end test has verified
the actual host, database, archive restoration and isolation boundary. A
successful unit test is not a substitute. Host-level agents are independent
per region; cross-region access requires an authenticated regional agent
transport, not a public unauthenticated port.

