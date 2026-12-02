# CortenDesk 1.23.1 and 1.23.2 integration

The merge retains StatusDesk organization accounting, client API authorization,
TXT organization import, report filters/XLSX, IP blocks and read-only fail2ban UI.
The searchable device organization picker displays server validation errors.
Production dependencies follow upstream security releases; distribution-only
dependencies and the maintained test runner remain present.

## Recovery point before any production change

Current server: StatusDesk Console 1.23.0-status.15, revision
`d5cf8ab8778e235cbe0b3bdd3362163e03da7b08`.
Private server backup: `/srv/statusdesk-before-upstream-20261202T183028Z`.
The verified archive includes mounted data, both SQLite databases snapshotted
using SQLite backup, branding, host security configuration and keys. Container
and image metadata and SHA-256 checksums are retained privately on the server.
No services were stopped and no production data was modified during backup.
This is the pre-upgrade recovery point; later sessions are not part of it.

## Migration review required before deployment

Upstream adds an address-book note column and a one-time migration clearing
`relay_server` on embedded installs. Inspect the stored relay pool, saved field
and runtime environment on a private copy. Verify that the post-migration
advertised relay is correct before authorizing a production restart.
A schema-only downgrade cannot restore the cleared relay field: full recovery
must use the retained pre-upgrade database/settings and the previous image.

Test configuration permits only in-memory SQLite or a MySQL/MariaDB database
ending in `_test`. The upstream test case disables real hbbs/hbbr console calls.
Prepared changes must not deploy or restart the live server automatically.
