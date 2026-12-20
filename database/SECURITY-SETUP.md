# SPP security and backup setup

## Before deploying
1. Export the live database through phpMyAdmin (Custom export, SQL, all tables) and store it securely outside the web root. Do not commit exports, passwords, database defaults files or recovery codes to Git.
2. Confirm you know at least one existing account's actual password. The former demo-password bypass is removed; only the password hash in MySQL is accepted. Existing valid passwords continue to work. New registrations, password changes and recovery require at least 12 characters, including one lowercase letter, one uppercase letter, one number and one ASCII special character (maximum 72 UTF-8 bytes). Existing logged-in sessions must sign in again.
3. Students, lecturers and advisors can access registration. Staff registration requires a correct, unexpired, unused invitation issued by an authenticated admin for that staff role, ID and email. Admin accounts cannot be publicly registered. Existing orphan academic records still cannot be claimed from public registration. Admins should independently verify staff identity before sending invitations privately. Do not use shared demo passwords for real deployments. Verified email/MFA and institution-controlled student provisioning are further recommended.
4. The app creates `spp_auth_limits`, `spp_security_events` and `spp_recovery_codes` on first security use and `spp_staff_invitations` on first staff invitation use. If the MySQL account cannot create tables, ask the host to grant the appropriate permission or run `security-migration.sql` in phpMyAdmin. This migration is additive; do not import the original database dump over live data.
5. Serve the app over HTTPS. Configure the web host to redirect HTTP to HTTPS and prevent public access to configuration, the database directory and Git metadata. Verify from a public browser that private files cannot be downloaded. The application does not assume host HTTPS redirect/HSTS settings.
6. After sign-in, open Edit Profile and generate a recovery code using your current password. Save it in a password manager. The code expires after 180 days and is single-use; a password change revokes the stored code. If no code exists, the owner must verify the user's identity and perform a trusted password reset. Do not use shared demo passwords in production.

## Security checks
- Invalid password, account or role should show a generic message, and repeated attempts should stop within the 15-minute window.
- Try the former demo password after changing a test account's password: it must fail unless that password is actually stored (do not use it).
- Sign in with a test account in two browser sessions, change the password in one, and confirm the other must log in again.
- Generate a recovery code for a test account, sign out, recover with the code, then verify the same code cannot be used again.
- Review the account activity list from Edit Profile. The table stores event type and time but no plaintext password or recovery code. Old entries are cleaned opportunistically, and the user sees the previous 90 days.
- Verify students/lecturers/advisors cannot create staff invitations, and student data still remains scoped to each login.

## Admin role setup (existing databases)
- Take a fresh backup. Run `database/admin-role-migration.sql` in the existing database to append the Admin role and revoke any unused invitations created by non-admin accounts. Do not import the full original database dump.
- Privately provision the first administrator through the system owner. For a local demo, the separately supplied admin setup SQL creates the requested demonstration account with a hashed password (and includes the role migration). It never overwrites any existing account.
- Admin login uses the Admin tab on the existing Login form. Public registration still offers only Student, Lecturer and Advisor. Never expose a known demo admin password on a public deployment; replace it with a unique strong password before hosting publicly.
- Confirm an admin can create a new subject and generate/revoke invitations. Confirm the Advisor dashboard has only its original advisee overview and detail, and direct requests to both management APIs return 403 for a signed-in advisor. Other academic APIs retain their original role limits.
- Verify the admin profile and password change work. The admin role is intentionally limited to subject catalogue and invitation management; it does not grant access to student marks or risk reports.

## Staff invitation checks
- Sign in as an admin. Open Staff Invitations and enter the approved person's staff ID, email, role and your current password.
- Copy the code and deliver it through a trusted private channel; it cannot be recovered from history. Codes are valid for 7 days, can only be used once, and can be revoked by an admin before use. The database stores only the code hash.
- Test registration as the intended staff member, with matching role, ID and email. Verify a second use fails, a wrong role/ID/email fails, and expired or revoked codes fail. Verify a failed account insert does not consume the invitation.
- Verify unauthenticated users, students, lecturers and advisors cannot access the invitation API or subject creation endpoints (including the legacy advisor_courses.php URL). Verify staff registration requires a valid admin-issued code and that no public request can register an admin.
- A trusted admin is required to bootstrap invitations. Admins can see the latest 100 invitations and revoke any outstanding valid invitation. Existing unused advisor-issued codes cease to be valid; issue replacement codes from the admin dashboard. Completed staff registrations and invitation history remain intact.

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
