<style>
#bm-feed{display:grid;gap:16px;color:#172948;font-size:14px;min-width:0;grid-template-columns:minmax(0,1fr)}
.bm-strip,.bm-case,.bm-panel h3,#bm-alert{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.bm-strip,.bm-grid article,.bm-panel{background:#fff;border:1px solid #dfe6f1;border-radius:16px}
.bm-strip{padding:12px 18px;color:#495e7c;font-size:13px}
.bm-strip button,#bm-refresh{color:#174fc6;font-weight:650;background:#edf4ff;padding:8px 13px;border-radius:10px;margin-left:auto;cursor:pointer}
.bm-good{color:#047454!important}.bm-warn{color:#975515!important}.bm-red{color:#b42335!important}
.bm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,195px),1fr));gap:14px}
.bm-grid article,.bm-panel{padding:18px 20px;min-width:0}
.bm-grid strong{display:block;font-size:32px;font-variant-numeric:tabular-nums;margin:6px 0}
.bm-grid span,.bm-panel h3{font-weight:650}
#bm-feed small,.bm-panel p{color:#566783;font-size:12px;line-height:1.6;font-weight:450}
.bm-panel h3{justify-content:space-between;margin:0 0 12px;font-size:16px}
.bm-panel p{margin:8px 0 0}.bm-case{border-top:1px solid #e6ecf4;padding:14px 0;overflow-wrap:anywhere}
.bm-case b{font-size:11px;letter-spacing:.08em}.bm-case small{display:block;margin-top:4px}
.bm-scroll{overflow:auto;max-height:370px}.bm-scroll table{width:100%;white-space:nowrap;border-collapse:collapse;text-align:left}
.bm-scroll th,.bm-scroll td{padding:11px 14px;font-size:13px;border-bottom:1px solid #edf0f6}
.bm-scroll th{position:sticky;top:0;background:#f4f7fc;color:#425579}
#bm-alert{position:fixed;right:18px;bottom:18px;z-index:1000;max-width:calc(100vw - 36px);color:#fff;background:#862238;box-shadow:0 8px 25px #13285333;border-radius:14px;padding:16px}
#bm-alert[hidden]{display:none}#bm-alert button{color:white;font-weight:600;cursor:pointer}
#bm-count.hot{background:#c52542;color:#fff}
@media(max-width:600px){
.bm-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.bm-grid article,.bm-panel,.bm-strip{padding:12px}
.bm-grid span{font-size:13px}.bm-grid strong{font-size:24px}
.bm-strip,.bm-panel h3{gap:7px}.bm-strip button{margin-left:0}
}
</style>
<div id="bm-alert" hidden role="alert"><span></span><button type="button" data-admin-view="monitor">View alerts ↗</button><button type="button" aria-label="Dismiss billing notification">✕</button></div>
<script>
(() => {
    const feed = document.getElementById('bm-feed'), badge = document.getElementById('bm-count'), alertBox = document.getElementById('bm-alert');
    const refresh = document.getElementById('bm-refresh');
    let busy = false, previous = new Set();
    const notify = text => { alertBox.querySelector('span').textContent = text; alertBox.hidden = false; };
    alertBox.addEventListener('click', e => { if(e.target.closest('button')) alertBox.hidden = true; });
    async function check() {
        if (busy || document.hidden) return;
        busy = refresh.disabled = true;
        try {
            const response = await fetch(feed.dataset.url, {cache:'no-store',redirect:'error',headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(15000)});
            if (!response.ok) throw Error();
            const data = await response.json();
            const positions = [...feed.querySelectorAll('.bm-scroll')].map(el => [el.scrollLeft,el.scrollTop]);
            {
                feed.innerHTML = data.html;
                feed.querySelectorAll('.bm-scroll').forEach((el,i) => { if (positions[i]) el.scrollTo(...positions[i]); });
            }
            badge.textContent = data.keys.length;
            badge.classList.toggle('hot', !!data.keys.length);
            if (data.keys.some(key => !previous.has(key))) {
                notify(data.missing ? 'Billing · Check payment access ('+data.missing+').' : 'Billing · Review open alerts ('+data.keys.length+').');
            } else if (!data.keys.length) {
                alertBox.hidden = true;
            }
            previous = new Set(data.keys);
            refresh.textContent = 'Refresh ↻';
        } catch {
            badge.textContent = '!';
            badge.classList.add('hot');
            refresh.textContent = 'Data stale · Retry';
            if (!previous.has('offline')) notify('Billing monitor unavailable. Refresh or sign in again.');
            previous.add('offline');
        } finally { busy = refresh.disabled = false; }
    }
    refresh.onclick = check;
    document.addEventListener('visibilitychange',check);
    document.querySelector('[data-admin-view="monitor"]').addEventListener('click', check);
    let lastActivity = Date.now();
    for (const event of ['pointerdown','keydown','scroll']) {
        window.addEventListener(event, () => { const paused = Date.now()-lastActivity >= 900000; lastActivity = Date.now(); if (paused) check(); }, {passive:true});
    }
    check();
    setInterval(() => {
        if (Date.now() - lastActivity < 900000) check();
        else {
            refresh.textContent = 'Paused · Refresh';
            badge.textContent = '…';
        }
    }, 60000);
})();
</script>
