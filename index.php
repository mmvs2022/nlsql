<?php
declare(strict_types=1);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NL SQL Chat</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
<div class="app-shell">
    <div class="shell">
        <aside class="panel sidebar">
            <div class="brand">
                <div class="eyebrow">Natural Language SQL</div>
                <h1>Talk to your database.</h1>
                <p class="muted">Ask naturally, explore faster, and turn every question into a clear answer you can act on.</p>
            </div>

            <div class="block">
                <div class="section-head">
                    <h2>Connection</h2>
                    <div id="connectionStatus" class="status-pill offline">
                        <span class="status-dot"></span>
                        <span>Disconnected</span>
                    </div>
                </div>

                <form id="connectForm" class="grid">
                    <label>
                        Driver
                        <select id="driver" name="driver">
                            <option value="mysql">MySQL / MariaDB</option>
                            <option value="sqlite">SQLite</option>
                            <option value="pgsql">PostgreSQL</option>
                            <option value="sqlsrv">SQL Server</option>
                        </select>
                    </label>

                    <div class="driver-fields" data-driver-group="network">
                        <div class="grid two">
                            <label>
                                Host
                                <input id="host" name="host" type="text" placeholder="127.0.0.1" value="127.0.0.1">
                            </label>
                            <label>
                                Port
                                <input id="port" name="port" type="text" placeholder="3306" value="3306">
                            </label>
                        </div>

                        <label>
                            Database
                            <input id="database" name="database" type="text" placeholder="your_database">
                        </label>

                        <div class="grid two">
                            <label>
                                Username
                                <input id="username" name="username" type="text" placeholder="root">
                            </label>
                            <label>
                                Password
                                <input id="password" name="password" type="password" placeholder="********">
                            </label>
                        </div>
                    </div>

                    <div class="driver-fields" data-driver-group="sqlite" hidden>
                        <label>
                            SQLite File Path
                            <input id="sqlitePath" name="sqlite_path" type="text" placeholder="C:\xampp\htdocs\data\app.sqlite">
                        </label>
                    </div>

                    <div class="grid two">
                        <label>
                            OpenAI API Key
                            <input id="openaiKey" name="openai_key" type="password" placeholder="sk-...">
                        </label>
                        <label>
                            Model
                            <input id="model" name="model" type="text" value="gpt-5.4-mini" placeholder="gpt-5.4-mini">
                        </label>
                    </div>

                    <div class="fine">Read-only mode is enforced. Only generated query statements are accepted and any write operation is blocked.</div>

                    <button class="primary action-button" id="connectionActionButton" type="submit">Connect</button>
                </form>
            </div>

            <div class="block">
                <h2>Session Cache</h2>
            <div class="meta-grid">
                <div class="metric">
                    Tables
                    <strong id="tableCount">0</strong>
                </div>
                <div class="metric">
                    Columns
                    <strong id="columnCount">0</strong>
                </div>
                <div class="metric">
                    Thread Cost
                    <strong id="threadCost">$0.0000</strong>
                </div>
                <div class="metric">
                    Total Cost
                    <strong id="overallCost">$0.0000</strong>
                </div>
            </div>
                <div class="pill-row" id="sessionMeta">
                    <div class="mini-pill">No active session</div>
                </div>
            </div>

            <div class="block">
                <h2>Environment</h2>
                <div class="fine" id="driversInfo">Loading PDO drivers...</div>
            </div>
        </aside>

        <main class="panel main">
            <header class="chat-header">
                <div>
                    <div class="eyebrow">Chat Thread</div>
                    <h2 id="currentThreadTitle">New thread</h2>
                    <div class="fine top-gap" id="headerMeta">Connect to start.</div>
                </div>

                <div class="header-actions">
                    <button class="icon-button" id="themeToggle" type="button" aria-label="Toggle theme">
                        <span class="theme-icon theme-icon-sun" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="4"></circle>
                                <path d="M12 2v2.5"></path>
                                <path d="M12 19.5V22"></path>
                                <path d="M4.93 4.93l1.77 1.77"></path>
                                <path d="M17.3 17.3l1.77 1.77"></path>
                                <path d="M2 12h2.5"></path>
                                <path d="M19.5 12H22"></path>
                                <path d="M4.93 19.07l1.77-1.77"></path>
                                <path d="M17.3 6.7l1.77-1.77"></path>
                            </svg>
                        </span>
                        <span class="theme-icon theme-icon-moon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"></path>
                            </svg>
                        </span>
                    </button>

                    <button class="icon-button" id="threadMenuButton" type="button" aria-controls="threadDrawer" aria-expanded="false" aria-label="Open thread menu">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
                            <path d="M4 7h16"></path>
                            <path d="M4 12h16"></path>
                            <path d="M4 17h16"></path>
                        </svg>
                    </button>
                </div>
            </header>

            <div class="chat-scroll" id="chatScroll">
                <div class="empty-state" id="emptyState">
                    <div class="empty-card">
                        <h2>Start with a connection, then ask plain-English questions.</h2>
                        <p class="muted top-gap">Examples: "show the last 20 orders", "group revenue by month", "now only for active customers", "explain the previous result".</p>
                        <div class="chips">
                            <button class="chip" type="button" data-prompt="Show the first 10 rows from each major table so I can understand the database.">Schema tour</button>
                            <button class="chip" type="button" data-prompt="List the top 10 customers by total spend in the last 30 days.">Top customers</button>
                            <button class="chip" type="button" data-prompt="Compare monthly sales for this year versus last year.">Monthly comparison</button>
                        </div>
                    </div>
                </div>
                <div id="threadRoot" hidden></div>
            </div>

            <div class="composer">
                <div class="banner" id="errorBanner"></div>
                <form id="chatForm" class="grid">
                    <label>
                        Ask a database question
                        <textarea id="messageInput" placeholder="Ask for data, filters, summaries, or a follow-up question..." disabled></textarea>
                    </label>
                    <div class="composer-row">
                        <div class="hint" id="composerHint">Connect and cache a schema snapshot before sending messages.</div>
                        <button class="primary" id="sendButton" type="submit" disabled>Send</button>
                    </div>
                </form>
            </div>
        </main>
    </div>

    <div class="drawer-backdrop" id="drawerBackdrop" hidden></div>

    <aside class="thread-drawer" id="threadDrawer" aria-hidden="true">
        <div class="drawer-head">
            <div>
                <div class="eyebrow">Threads</div>
                <h2>Conversations</h2>
            </div>
            <button class="icon-button" id="closeDrawerButton" type="button" aria-label="Close thread menu">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
                    <path d="M6 6l12 12"></path>
                    <path d="M18 6L6 18"></path>
                </svg>
            </button>
        </div>

        <button class="primary drawer-action" id="newThreadButton" type="button">New Thread</button>
        <div class="thread-list" id="threadList"></div>
    </aside>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="assets/app.js"></script>
</body>
</html>
