# BirrWise — Personal Expense Tracker

A responsive PHP + MySQL personal finance tracker using Ethiopian Birr (ETB).

## Features
- Registration, login, logout, password hashing and session protection
- Income, expense, deposit and withdrawal tracking
- Category management
- Balance and dashboard summaries
- Date-filtered transaction history, search and pagination
- Daily, weekly, monthly, yearly and custom-period reports
- Detailed report with reason/source, category and payment method
- CSV export
- ETB formatting
- Responsive layout and light/dark theme
- PDO prepared statements, CSRF tokens and server-side validation

## Requirements
- PHP 8.1+ (8.2+ recommended)
- MySQL 5.7+ or MariaDB 10.4+
- PHP extensions: PDO, pdo_mysql, mbstring
- XAMPP, WAMP, LAMP or a PHP-capable web host

## Local installation (XAMPP)
1. Extract the project folder into `C:\xampp\htdocs\`.
2. Start Apache and MySQL from XAMPP Control Panel.
3. Open `http://localhost/phpmyadmin`.
4. Import `database/expense_tracker.sql`.
5. If your MySQL credentials differ from XAMPP defaults, edit `config/config.php`.
6. Open `http://localhost/expense_tracker/` (adjust folder name if renamed).
7. Register your personal account. Default categories are created automatically.

## Database configuration
Default local configuration:
- Host: `localhost`
- Database: `personal_expense_tracker`
- Username: `root`
- Password: blank

For production, set `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASS` environment variables where supported, or update config/config.php. Do not expose config files or database credentials publicly.

## Financial treatment
- Income and deposits increase the tracked cash balance.
- Expenses and withdrawals decrease the tracked cash balance.
- Deposits and withdrawals are reported separately and are not counted as income or expenses.
- Expenses and withdrawals are blocked if they exceed the current available balance.
- All report totals are based on the selected transaction dates.
- This starter app tracks one combined cash position; it does not yet reconcile separate bank, cash or mobile-wallet balances.

## Important production checklist
Before public deployment:
- Serve only over HTTPS.
- Use a dedicated MySQL user with least-privilege permissions.
- Keep database credentials outside the web root.
- Disable PHP error display and enable private error logging.
- Configure automated database backups and test restoration.
- Add rate limiting / login throttling and email-based password recovery if deploying publicly.
- Review local legal, privacy and data-retention requirements.

## Notes
The app uses Chart.js from a CDN and Google Fonts. Dashboard charts and typography need an internet connection; core PHP transaction features do not rely on those assets.
