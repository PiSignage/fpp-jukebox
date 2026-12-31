<?php require_once __DIR__ . '/config/assets.php'; ?>
<div class="container-fluid" id="jukeboxReport">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2"><h2>Jukebox Statistics</h2><a class="btn btn-secondary" href="plugin.php?plugin=fpp-jukebox&amp;page=status.php">Back to Status</a></div>
    <p>Guest playback starts, accepted requests and queue activity. Background playback is excluded. Starts do not imply completion.</p>
    <div class="d-flex flex-wrap gap-2 align-items-end mb-3">
        <label>Period <select id="jrPeriod" class="form-select">
            <option value="all">All time</option><option value="today">Today</option>
            <option value="yesterday">Yesterday</option><option value="7">Last 7 days</option>
            <option value="30">Last 30 days</option><option value="custom">Custom dates</option>
        </select></label>
        <label>From <input type="date" id="jrFrom" class="form-control"></label>
        <label>To <input type="date" id="jrTo" class="form-control"></label>
        <button id="jrRefresh" class="btn btn-primary">Refresh</button>
        <button id="jrExport" class="btn btn-secondary" disabled>Export songs CSV</button>
        <button id="jrReset" class="btn btn-danger" disabled>Reset statistics</button>
    </div>
    <p id="jrMessage" role="status"></p>
    <div id="jrCards" class="row g-3 mb-3"></div>
    <div class="row g-3 mb-3">
        <div class="col-md-6"><div class="card p-3"><h4>Daily starts</h4><canvas id="jrDaily"></canvas></div></div>
        <div class="col-md-6"><div class="card p-3"><h4>Starts by hour</h4><canvas id="jrHourly"></canvas></div></div>
    </div>
    <div class="card p-3 mb-3"><h4>Popular songs</h4><div class="table-responsive"><table class="table"><thead><tr><th>Sequence</th><th>Starts</th><th>Share</th></tr></thead><tbody id="jrSongs"></tbody></table></div></div>
    <div class="card p-3"><h4>Recorded activity</h4><div class="d-flex flex-wrap gap-2 mb-3"><label>Event <select id="jrKind" class="form-select"><option value="">All events</option><option value="accepted">Accepted</option><option value="started">Started</option><option value="cancelled">Cancelled</option></select></label><label>Sequence (exact filename) <input id="jrSequence" class="form-control"></label></div><p id="jrOutcome"></p><div class="table-responsive"><table class="table"><thead><tr><th>Time</th><th>Sequence</th><th>Event</th><th>Queue wait</th><th>Queue depth</th><th>Request ID</th></tr></thead><tbody id="jrRecent"></tbody></table></div><p id="jrActivityMessage" role="status"></p><div class="d-flex gap-2"><button class="btn btn-secondary" id="jrMore" disabled>Load more</button><button class="btn btn-secondary" id="jrActivityExport" disabled>Export all matching activity CSV</button></div></div>
</div>
<script src="<?= htmlspecialchars(jukeboxAssetUrl('js/vendor/chart.umd.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script>
(() => {
    const el = id => document.getElementById('jr' + id);
    const base = '/api/plugin/fpp-jukebox/statistics';
    let data, songs = [], charts = [], busy = false, activity = [], cursor = null, activityGeneration = 0;
    const day = d => [d.getFullYear(), String(d.getMonth()+1).padStart(2,'0'), String(d.getDate()).padStart(2,'0')].join('-');
    function bounds() {
        const p = el('Period').value;
        if (p === 'all') return ['', ''];
        if (p === 'custom') return [el('From').value, el('To').value];
        const end = new Date(data.todayDate + 'T12:00:00');
        if (p === 'yesterday') end.setDate(end.getDate()-1);
        const start = new Date(end);
        if (p === '7' || p === '30') start.setDate(start.getDate()-Number(p)+1);
        return [day(start), day(end)];
    }
    function row(body, values) {
        const tr = body.insertRow();
        values.forEach(value => { tr.insertCell().textContent = value; });
    }
    function render() {
        if (!data) return;
        const [from,to] = bounds();
        const custom = el('Period').value === 'custom';
        el('From').disabled = el('To').disabled = !custom;
        if (custom && (!from || !to || from > to)) {
            el('Message').textContent = 'Choose a valid date range.';
            el('Export').disabled = true;
            activityGeneration++; activity=[]; cursor=null; el('Recent').replaceChildren(); el('More').disabled=true; el('ActivityExport').disabled=true;
            return;
        }
        const includes = d => (!from || d >= from) && (!to || d <= to);
        const totals = Object.entries(data.dailyTotals || {}).filter(([d]) => includes(d)).sort();
        const counts = new Map();
        let starts = 0, requests = 0, queued = 0, depth = 0, maxDepth = 0, waits = 0, waitSum = 0, maxWait = 0;
        const hours = Array(24).fill(0);
        for (const [d,v] of totals) {
            starts += v.plays;
            Object.entries(v.sequences || {}).forEach(([s,n]) => counts.set(s,(counts.get(s)||0)+Number(n)));
            const x = (data.dailyDetails || {})[d] || {};
            requests += x.acceptedRequests || 0; queued += x.queuedRequests || 0;
            depth += x.queueLengthTotal || 0; maxDepth = Math.max(maxDepth,x.queueLengthMax || 0);
            waits += x.waitCount || 0; waitSum += x.waitTotalSeconds || 0; maxWait = Math.max(maxWait,x.waitMaxSeconds || 0);
            Object.entries(x.hours || {}).forEach(([h,n]) => { if (/^\d{1,2}$/.test(h) && Number(h)<24) hours[Number(h)] += Number(n); });
        }
        if (!from && !to) {
            starts = data.totalPlays;
            counts.clear();
            Object.entries(data.sequences || {}).forEach(([s,n]) => counts.set(s,Number(n)));
        }
        songs = [...counts].sort((a,b) => b[1]-a[1] || a[0].localeCompare(b[0]));
        el('Cards').replaceChildren();
        const peak = Math.max(...hours);
        for (const [label,value] of [['Confirmed starts',starts],['Unique songs',songs.length],['Recorded accepted requests',data.requestDetailSince ? requests : 'Not collected'],['Average queue depth at enqueue',queued ? (depth/queued).toFixed(1) : '—'],['Maximum queue depth',queued ? maxDepth : '—'],['Average queue wait',waits ? Math.round(waitSum/waits)+'s' : '—'],['Maximum queue wait',waits ? maxWait+'s' : '—'],['Busiest recorded hour',peak ? String(hours.indexOf(peak)).padStart(2,'0')+':00' : '—']]) {
            const col = document.createElement('div'); col.className='col-md-3';
            const card = document.createElement('div'); card.className='card p-3 h-100';
            const title = document.createElement('strong'); title.textContent=label;
            const number = document.createElement('div'); number.className='fs-3'; number.textContent=value;
            card.append(title,number); col.append(card); el('Cards').append(col);
        }
        el('Songs').replaceChildren();
        songs.forEach(([s,n]) => row(el('Songs'),[s,n,starts ? (100*n/starts).toFixed(1)+'%' : '—']));
        loadActivity(true);
        charts.forEach(c => c.destroy()); charts=[];
        if (typeof Chart !== 'undefined') {
            for (const [id,labels,values] of [['Daily',totals.map(x=>x[0]),totals.map(x=>x[1].plays)],['Hourly',hours.map((_,i)=>String(i).padStart(2,'0')+':00'),hours]]) {
                charts.push(new Chart(el(id),{type:'bar',data:{labels,datasets:[{label:'Confirmed starts',data:values}]},options:{scales:{y:{beginAtZero:true,ticks:{precision:0}}}}}));
            }
        }
        el('Message').textContent = 'Detailed request collection: '+(data.requestDetailSince ? new Date(data.requestDetailSince*1000).toLocaleString() : 'not yet started')+'. Older records may have incomplete detail. Reporting timezone: '+data.timezone+' .';
        el('Export').disabled=false;
    }
    const formatTime = timestamp => new Date(timestamp*1000).toLocaleString('en-GB',{timeZone:data.timezone});
    async function loadActivity(reset) {
        if (reset) {
            activityGeneration++;
            activity=[]; cursor=null; el('Recent').replaceChildren();
        }
        const generation=activityGeneration;
        el('More').disabled=true; el('ActivityExport').disabled=true;
        el('ActivityMessage').textContent='Loading activity…';
        const [from,to]=bounds();
        const params=new URLSearchParams({from,to,kind:el('Kind').value,sequence:el('Sequence').value.trim()});
        if (cursor !== null) params.set('before',cursor);
        try {
            const response=await fetch(base+'/activity?'+params,{cache:'no-store'});
            const result=await response.json();
            if (!response.ok || !result.success) throw Error('Activity unavailable');
            if (generation!==activityGeneration) return;
            activity.push(...result.activity);
            result.activity.forEach(p=>row(el('Recent'),[formatTime(p.timestamp),p.sequence,p.kind,p.waitSeconds ?? '—',p.queueDepth ?? '—',p.requestId ?? '—']));
            cursor=result.nextBefore;
            el('More').disabled=cursor===null;
            el('ActivityExport').disabled=!activity.length;
            el('Outcome').textContent=Object.entries(result.eventCounts || {}).map(([k,n])=>k+': '+n).join(' · ');
            el('ActivityMessage').textContent=activity.length+' records loaded'+(cursor===null?'':' — more available')+'. Older history may be incomplete.';
        } catch(e) {
            if (generation!==activityGeneration) return;
            el('ActivityMessage').textContent=e.message;
            el('More').disabled=cursor===null;
        }
    }
    el('More').addEventListener('click',()=>loadActivity(false));
    ['Kind','Sequence'].forEach(id=>el(id).addEventListener('change',()=>{if(data && !(el('Period').value==='custom' && (!el('From').value || !el('To').value || el('From').value>el('To').value))) loadActivity(true);}));
    el('ActivityExport').addEventListener('click',async()=>{
        const generation=activityGeneration;
        el('ActivityExport').disabled=true;
        const [from,to]=bounds();
        const params=new URLSearchParams({from,to,kind:el('Kind').value,sequence:el('Sequence').value.trim()});
        const exported=[];
        try {
            do {
                const response=await fetch(base+'/activity?'+params,{cache:'no-store'});
                const result=await response.json();
                if (!response.ok || !result.success) throw Error('Export failed');
                if(generation!==activityGeneration) return;
                exported.push(...result.activity);
                if(result.nextBefore===null) break;
                params.set('before',result.nextBefore);
            } while(true);
        const escape = v => '"'+String(v ?? '').replace(/^[\s]*[=+@-]/,m=>"'"+m).replace(/"/g,'""')+'"';
        const csv=[['Time','Sequence','Event','Wait seconds','Queue depth','Request ID'],...exported.map(p=>[formatTime(p.timestamp),p.sequence,p.kind,p.waitSeconds,p.queueDepth,p.requestId])].map(r=>r.map(escape).join(',')).join('\r\n');
        const url=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));
        const a=document.createElement('a'); a.href=url; a.download='jukebox-activity.csv'; a.click(); setTimeout(()=>URL.revokeObjectURL(url),1000);
        } catch(e) { if(generation===activityGeneration) el('ActivityMessage').textContent=e.message; } finally { if(generation===activityGeneration) el('ActivityExport').disabled=!activity.length; }
    });
    async function load() {
        if (busy) return;
        busy=true; el('Refresh').disabled=true; el('Reset').disabled=true;
        try {
            const response=await fetch(base,{cache:'no-store'});
            const result=await response.json();
            if (!response.ok || !result.success) throw Error('Statistics unavailable');
            data=result; render(); el('Reset').disabled=false;
        } catch(e) { el('Message').textContent=e.message; el('Export').disabled=true; }
        finally { busy=false; el('Refresh').disabled=false; }
    }
    ['Period','From','To'].forEach(id=>el(id).addEventListener('change',render));
    el('Refresh').addEventListener('click',load);
    el('Export').addEventListener('click',()=>{
        const escape = v => '"'+String(v).replace(/^[\s]*[=+@-]/,m=>"'"+m).replace(/"/g,'""')+'"';
        const csv = [['Sequence','Confirmed starts'],...songs].map(r=>r.map(escape).join(',')).join('\r\n');
        const url=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));
        const a=document.createElement('a'); a.href=url; a.download='jukebox-statistics.csv'; a.click(); setTimeout(()=>URL.revokeObjectURL(url),1000);
    });
    el('Reset').addEventListener('click',async()=>{
        if (busy || !confirm('Permanently reset all Jukebox statistics?')) return;
        busy=true; el('Reset').disabled=true; el('Export').disabled=true;
        try {
            const response=await fetch(base+'/reset',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'});
            if (!response.ok || !(await response.json()).success) throw Error('Reset failed');
            busy=false; await load();
        } catch(e) { el('Message').textContent=e.message; busy=false; el('Reset').disabled=false; }
    });
    load();
})();
</script>
