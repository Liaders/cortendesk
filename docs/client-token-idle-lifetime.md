# Client token inactivity lifetime

ClientToken authentication extends expires_at to 30 days after successful authentication. Background authenticated API requests count as activity. An inactive account cannot renew. Expired and deleted rows are never recreated. Conditional SQL CASE expressions preserve later timestamps from concurrent requests.

Exact activity is stored on every authenticated request, at the existing database timestamp precision of one second. This replaces the existing last_used_at write with a single UPDATE of both timestamps, followed by a validity check. Hourly throttling was rejected because it can shorten the idle lifetime. No additional cache or scheduler is required.

The data migration processes batches of 200. Only records unexpired at migration start are extended, using last_used_at or created_at, and never shortening an existing expiry. Previously unlimited records receive a finite deadline, with a 30-day transition window if their known activity is already old or missing. Expired records remain expired even if last_used_at is recent. Optimistic conditions prevent overwriting concurrent renewal or restoring deleted records. Rollback deliberately does not shorten deadlines.

ServerLink already filters expires_at. No ClientToken pruning command exists in this checkout. Enrollment checks isValid. Integration API tokens, web sessions, invitation expiry, password grants and OIDC challenges are unchanged. Existing midnight password-grant tests are run alongside the new activity tests.

Deployment requires the migration. Prepared locally only. No production changes or restarts were performed.
