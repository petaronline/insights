    </main>
</div>

<script>
// Auto-sync tick — if last sync was >15 min ago, kick off a background sync.
// Server returns immediately; the actual sync runs detached.
(function() {
    try {
        var lastTickKey = '__sync_tick_last';
        var last = parseInt(window.localStorage.getItem(lastTickKey) || '0', 10);
        var now = Date.now();
        if (now - last < 15 * 60 * 1000) return;  // <15 min — skip
        window.localStorage.setItem(lastTickKey, String(now));
        // Fire and (mostly) forget
        fetch('api/sync_tick.php', { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .catch(function() { /* ignore */ });
    } catch (e) { /* ignore localStorage failures */ }
})();
</script>
</body>
</html>
