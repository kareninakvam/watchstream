<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Watchstream · Chat simulator</title>
@if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@endif
</head>
<body>
<svg xmlns="http://www.w3.org/2000/svg" style="display:none">
<symbol id="cat" viewBox="0 0 32 32"><path fill="currentColor" d="M3 6h4v2h3v2h12V8h3V6h4v18h-3v3H6v-3H3z"/><path stroke="#211830" stroke-width="3" d="M10 15v4m12-4v4"/><path stroke="#211830" stroke-width="2" d="M14 20h4"/></symbol>
<symbol id="coin" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" fill="#ffbd5b" stroke="#ffe38a"/><path fill="#a45a19" stroke="none" d="m12 5 5 7-5 7-5-7z"/></symbol>
<symbol id="back" viewBox="0 0 24 24"><path d="M3 11a9 9 0 1 1 2 7M3 4v7h7"/></symbol>
<symbol id="skip" viewBox="0 0 24 24"><path d="m5 5 10 7-10 7zM19 5v14"/></symbol>
<symbol id="clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l4 2"/></symbol>
<symbol id="chat" viewBox="0 0 24 24"><path d="M4 4h16v13h-9l-5 4v-4H4zM9 9v3m6-3v3"/></symbol>
<symbol id="help" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 4 2L12 12.5v1M12 16h.01"/></symbol>
</svg>
<header><nav>
<a href="/" class="brand"><svg viewBox="0 0 36 32" aria-hidden="true"><path fill="#a680ff" d="M0 5h8l6 14 4-9 4 9 6-14h8L25 28h-6l-1-3-1 3h-6z"/><path fill="#f4ebff" d="M15 1v9l8-4.5z"/></svg>Watchstream</a>
<span class="mode">Simulator</span>
<button id="guide"><svg><use href="#help"/></svg>How it works</button>
<span class="avatar"><svg><use href="#cat"/></svg></span>
</nav></header>
@if (app()->environment('local','testing'))
<main>
<section class="stream">
<div class="scene">
<img src="/night.webp" alt="A cat in lavender headphones watching a pink sunset over a city skyline">
<div class="overlay"><b>● &nbsp;LIVE</b><time id="time">00:00:00</time></div>
</div>
<div class="title"><span class="avatar host"><svg><use href="#cat"/></svg></span>
<div><h1>Midnight Loops <span>·</span> Lo-fi beats to code to</h1><p>LunaFM <span class="verified">✓</span> <span class="tag">Music</span></p></div>
<button id="reset" title="Reset simulation" aria-label="Reset simulation"><svg><use href="#back"/></svg></button></div>
</section>
<aside>
<div class="chathead"><svg><use href="#chat"/></svg><h2>Live chat</h2><span>Simulated</span></div>
<div id="feed" role="log" aria-label="Chat messages">
<p class="intro">Welcome to LunaFM’s chat!</p>
<div id="samples"></div><div id="messages"></div>
</div>
<form id="send"><div class="compose"><input autocomplete="off" aria-label="Chat message" placeholder="Send a message…" maxlength="180" required><button aria-label="Send message"><svg viewBox="0 0 24 24"><path d="m3 3 18 9-18 9 3-9zM6 12h14"/></svg></button></div>
<small id="notice" role="status">Chat to earn 10 points every 5 minutes.</small></form>
</aside>
<section class="panel">
<div class="metric"><div><svg><use href="#coin"/></svg>Your points</div><strong id="balance">0</strong> <span>pts</span></div>
<div class="metric"><div><svg><use href="#clock"/></svg>Next window</div><strong id="remaining">05:00</strong></div>
<div class="actions"><button id="next"><svg><use href="#skip"/></svg>Next window</button><button disabled id="replay"><svg><use href="#back"/></svg>Replay event</button></div>
</section>
<section class="shop">
<div class="shop-head"><h2>Channel rewards</h2><button id="refresh">Refresh stock</button></div>
<div id="rewards"></div>
<p role="status" id="result"></p>
</section>
<dialog id="purchase" aria-labelledby="purchase-title">
<h2 id="purchase-title">Confirm redemption</h2>
<p id="summary"></p><p>Demo only. Your request will be pending delivery.</p>
<div class="actions"><button id="cancel">Cancel</button><button id="confirm">Redeem</button></div>
</dialog>
<section class="history"><h2>Point history</h2><div id="ledger">Send a message to earn your first points.</div></section>
</main>
@else
<main><h1>Watchstream · Local simulator only</h1></main>
@endif
<dialog id="helpbox"><h2>How it works</h2>
<p>Send a message as <b>You</b>. The other viewers are fictional. Only your messages enter the Redis queue.</p>
<p>Horizon processes your message. The first eligible message in each five-minute window earns 10 points. Try a second message, then skip to the next window.</p>
<p>Replay event sends the last processed job again. Check your history to see why the same event earns no extra points.</p>
<p>Spend points on simulated rewards. Stock is shared across viewers. Reset starts a new wallet and leaves inventory unchanged.</p>
<form method="dialog"><button>Got it</button></form></dialog>
</body></html>
