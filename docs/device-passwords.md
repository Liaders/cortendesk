# StatusDesk Console device password vault

The vault requires HTTPS and an independent 32-byte random key in DEVICE_PASSWORD_KEY, using the base64: prefix. Provision it through the deployment secret store and preserve it across upgrades. Back up the key separately from the database, and restrict access to the environment and Laravel configuration cache. Losing this key makes saved passwords unreadable. Replacing it requires a data re-encryption procedure. An empty key disables the feature. Run production with APP_DEBUG=false.

For OIDC, register the additional exact HTTPS redirect URI /password-confirmations/oidc/callback on the Console origin. The provider must support PKCE and return a signed auth_time for fresh authentication. Validate the callback against the deployed client registration and check the reverse proxy passes the correct HTTPS scheme.

The migration adds a separate table, without copying device or session history. Where a role named Модератор or Moderator exists, its device_password level becomes r (presence indicator). The migration creates a distinct role with its permissions and two-factor requirement, plus rw for password operations. No users are assigned automatically. For installations with other role names, set the corresponding levels in the role editor. Device visibility remains subject to existing device scope. Saving and deleting also require device management rights.

Use an off-host image build. Before a production rollout, back up the database, preserve the current image and provision the key. Test a new image and its migration against an isolated copy elsewhere. On a memory-constrained host, replace the Console container only during an approved switch; keep a single Console instance. An application rollback can leave the additive password table intact. Rolling back the database migration drops stored passwords.

The API contract for client integrators is DEVICE_PASSWORD_API_RU.md in the rdgen customization directory. All secret operations require fresh web-session or client-token-bound confirmation. Audit events identify the user, device and operation. A copy event records delivery for copying; OS clipboard success is known only to the client.

### Client policy and authenticated saves

Every page of GET /api/peers advertises device_passwords.version=1 and device_passwords.policy_version=1. GET /api/statusdesk/devices/{peer_id}/password-policy returns version, is_owned, can_save and can_reveal. Ownership compares the current account with the device owner. Both API routes use the existing device visibility scope; missing and inaccessible peers receive the same 404.

After a successful device login and explicit opt-in, POST /api/statusdesk/devices/{peer_id}/saved-password accepts a JSON password and returns {"saved":true}. It requires both reveal and the separate device_password_save:rw permission, and the same five-minute, session-bound grant as reveal. The upgrade grants this permission to roles already allowed to manage devices and vault passwords, preserving explicit overrides. Repeated saves of the same password preserve its ciphertext. Each authorized save is audited. Passwords are stored only in the device vault.

Remote login success, cancellation, local credential retention and connecting directly with a revealed password are enforced by the client. The write API cannot attest remote login success. See DEVICE_PASSWORD_SAVE_SERVER_RU.md in rdgen/customization for the client contract.
