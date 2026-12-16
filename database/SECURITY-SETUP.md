# SPP security and backup setup

## Before deploying
1. Export the live database through phpMyAdmin (Custom export, SQL, all tables) and store it securely outside the web root. Do not commit exports, passwords, database defaults files or recovery codes to Git.
2. Confirm you know at least one existing account's actual password. The former demo-password bypass is removed; only the password hash in MySQL is accepted. Existing valid passwords continue to work. New registrations and changes require 15 characters (maximum 72 UTF-8 bytes). Existing logged-in sessions must sign in again.
3. Public registration is student-only and rejects existing orphan academic records to prevent someone claiming them. Lecturer/advisor accounts and students with existing records must be provisioned by the verified system owner. There is no new Admin role. For real deployment, institution-controlled student provisioning and verified email/MFA are further recommended; a valid matric format alone is not identity verification.
4. The app creates three new tables on first security use: `spp_auth_limits`, `spp_security_events`, `spp_recovery_codes`. If the MySQL account cannot create tables, ask the host to grant the appropriate permission or run `security-migration.sql` in phpMyAdmin. This migration is additive; do not import the original database dump over live data.
5. Serve the app over HTTPS. Configure the web host to redirect HTTP to HTTPS and prevent public access to configuration, the database directory and Git metadata. Verify from a public browser that private files cannot be downloaded. The application does not assume host HTTPS redirect/HSTS settings.
6. After sign-in, open Edit Profile and generate a recovery code using your current password. Save it in a password manager. The code expires after 180 days and is single-use; a password change revokes the stored code. If no code exists, the owner must verify the user's identity and perform a trusted password reset. Do not use shared demo passwords in production.

## Security checks
- Invalid password, account or role should show a generic message, and repeated attempts should stop within the 15-minute window.
- Try the former demo password after changing a test account's password: it must fail unless that password is actually stored (do not use it).
- Sign in with a test account in two browser sessions, change the password in one, and confirm the other must log in again.
- Generate a recovery code for a test account, sign out, recover with the code, then verify the same code cannot be used again.
- Review the account activity list from Edit Profile. The table stores event type and time but no plaintext password or recovery code. Old entries are cleaned opportunistically, and the user sees the previous 90 days.
- Verify students cannot create staff accounts, and student data still remains scoped to each login.

## Backups
For shared hosting without a supported scheduler or remote database connection, use the hosting panel/phpMyAdmin export regularly. Keep encrypted copies privately, away from the web server, and periodically test a restore in a **separate test database**. Do not expose a web-triggered backup endpoint.

For a trusted machine with an authorised MySQL connection and installed `mysqldump`, create a private MySQL defaults file outside the repository:

```ini
[client]
host=YOUR_DATABASE_HOST
user=YOUR_BACKUP_USER
password=YOUR_PRIVATE_PASSWORD
```

Use a least-privilege backup account, an encrypted backup volume, and a TLS-protected MySQL connection configured for your host. Set file permissions to 600 and run:

```bash
bash database/security-backup.sh /private/mysql-backup.cnf YOUR_DATABASE_NAME /private/backups
```

Verify the resulting archive can be restored on a test database. If remote MySQL or scheduled jobs are not supported by your hosting plan, use the manual workflow. To automate on a supported trusted machine, use its operating-system scheduler to run the same command daily. The script rotates files older than 30 days only after a successful backup. No scheduler has been connected or configured by this patch.

## Limits
The changes improve authentication and account recovery, but are not a full penetration test or commercial security certification. Existing education records, demo accounts and credentials need independent review before production.
