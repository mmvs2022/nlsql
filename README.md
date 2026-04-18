# NL SQL Chat

NL SQL Chat is an open-source single-page data copilot for teams that want to query SQL databases in plain English without giving up visibility into the generated SQL.

It connects to a supported database, snapshots the schema once per session, converts natural-language requests into validated read-only SQL, executes the query, and keeps the conversation going through follow-up chat turns.

## Features

- Chat-style interface for multi-turn analysis
- One-time schema snapshot per session, reused across follow-up prompts
- Read-only SQL generation with validation and automatic repair on query failure
- Optional chart rendering for result sets that are suitable for visualization
- Per-thread and overall OpenAI usage and cost tracking
- Multiple chat threads in the same session
- Light and dark theme support
- Support for MySQL/MariaDB, PostgreSQL, SQLite, and SQL Server through PDO

## How It Works

1. The user enters database connection details and an OpenAI API key at runtime.
2. The app introspects the database schema once and stores that snapshot in the PHP session.
3. Each prompt is sent to OpenAI together with the cached schema and recent thread context.
4. The returned SQL is normalized, checked for read-only safety, and executed.
5. The result is shown in the chat UI, with an optional chart when the returned dataset is directly chartable.
6. Follow-up questions reuse the same schema snapshot instead of introspecting the database again.

## Security and Secrets

- This repository does not include any hardcoded OpenAI API key.
- The OpenAI key is expected to be supplied by the user at runtime.
- The key is stored only in the active PHP session for the current app session.
- Generated SQL is restricted to read-only statements; write and schema-changing operations are blocked.
- Do not commit real API keys, database credentials, customer data, or local override files into source control.

## Requirements

- PHP 8.2 or newer
- cURL enabled in PHP
- PDO enabled in PHP
- At least one database driver enabled: `pdo_mysql`, `pdo_pgsql`, `pdo_sqlite`, or `pdo_sqlsrv`
- An OpenAI API key with access to the Responses API
- A web server that can serve PHP

## Quick Start

1. Clone this repository into your PHP web root or deploy it to your preferred PHP host.
2. Enable the required PHP extensions for your target database.
3. Serve the project through PHP and open `index.php` in a browser.
4. Enter your database connection details.
5. Enter your OpenAI API key at runtime.
6. Start asking questions in natural language and refine them through follow-up prompts.

## Project Structure

- `index.php` - main application shell
- `assets/app.js` - client-side state, rendering, threads, charts, and chat actions
- `assets/styles.css` - application styling and layout
- `api.php` - HTTP request router
- `app.php` - session management, database access, OpenAI integration, SQL validation, and result shaping

## Deployment Notes

- Put the app behind authentication before exposing it to a shared or public environment.
- Use HTTPS and secure PHP session settings in deployed environments.
- Enable only the PDO drivers you actually intend to support.
- Review database permissions carefully and prefer dedicated read-only database users.
- Keep real credentials out of the repository and out of screenshots, issues, and pull requests.

## Contributing

Issues and pull requests are welcome.

If you contribute, please keep the repository free of secrets, proprietary schema dumps, and customer data.

## License

This project is distributed under the terms of the license in `LICENSE`.
