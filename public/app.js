'use strict';
const $ = id => document.getElementById(id);
const GIB = 1073741824;
const labels = {healthy: 'Healthy', warning: 'Warning', critical: 'Critical', missing: 'Not reporting'};
let rows = [], zone = 'UTC', selected = '', busy = false, historyRequest = null, demoMode = false;
let editing = null, saving = false, editVersion = 0;
let copyNoticeTimeout = null;
const fmt = (n, digits = 1) => n == null ? '—' : Number(n).toLocaleString('en-GB', {maximumFractionDigits: digits});
const time = (n, short = false) => n == null ? '—' : new Intl.DateTimeFormat('en-GB', {
    timeZone: zone, month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
    ...(short ? {} : {year: 'numeric', second: '2-digit'}), hourCycle: 'h23'
}).format(new Date(n * 1000));
function duration(s) {
    if (s == null) return '—';
    if (s < 0) return 'Clock ahead';
    if (s < 60) return `${Math.floor(s)}s`;
    if (s < 3600) return `${Math.floor(s/60)}m`;
    if (s < 86400) return `${Math.floor(s/3600)}h ${Math.floor(s%3600/60)}m`;
    return `${Math.floor(s/86400)}d ${Math.floor(s%86400/3600)}h`;
}
function el(tag, text, cls) {
    const node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (cls) node.className = cls;
    return node;
}
function metric(part, total, pct, kind, status = '') {
    const td = el('td', null, 'metric');
    if (part == null || total == null || pct == null) {
        td.append(el('strong', kind === 'swap' && total === 0 ? 'Disabled' : '—')); return td;
    }
    td.append(el('strong', `${fmt(part/GIB)} / ${fmt(total/GIB)} GiB`));
    const p = el('progress'); p.max = 100; p.value = Math.max(0, Math.min(100, pct));
    p.setAttribute('aria-label', `${kind} ${kind === 'swap' ? 'used' : 'available'}`);
    p.className = status;
    td.append(p, el('span', `${fmt(pct)}% ${kind === 'swap' ? 'used' : 'free'}`, 'small'));
    return td;
}
function showCopyNotice(message) {
    const notice = $('copy-status');
    clearTimeout(copyNoticeTimeout);
    notice.textContent = message;
    copyNoticeTimeout = setTimeout(() => { notice.textContent = ''; }, 4000);
}
// Return a command suitable for a POSIX shell, or the address alone if no usable login is known.
function sshCopyText(address, username) {
    if (typeof username !== 'string' || !username.trim() || /[\x00-\x1f\x7f]/.test(username)) return address;
    const login = /^[a-zA-Z0-9_.-]+$/.test(username) ? username : "'" + username.replace(/'/g, "'\\''") + "'";
    const endOptions = username.startsWith('-') ? '-- ' : '';
    return 'ssh ' + endOptions + login + '@' + address;
}
function ipAddressCell(row) {
    const td = el('td', null, 'ip-address');
    const address = typeof row.ip_address === 'string' ? row.ip_address.trim() : '';
    const username = typeof row.username === 'string' && row.username.trim() ? row.username : '';
    if (!address) {
        td.append(el('span', '—', 'ip-address-value'));
    } else {
        const line = el('div', null, 'ip-address-line');
        const value = el('span', address, 'ip-address-value');
        const text = sshCopyText(address, username);
        const isCommand = text !== address;
        const action = isCommand ? 'Copy SSH command' : 'Copy IP address';
        const copy = el('button', null, 'copy-ip'); copy.type = 'button';
        copy.title = action;
        copy.setAttribute('aria-label', `${action} for ${row.computer_name}: ${text}`);
        const icon = svgEl('svg', {viewBox:'0 0 24 24',width:14,height:14,fill:'none',stroke:'currentColor','stroke-width':1.8,'stroke-linecap':'round','stroke-linejoin':'round','aria-hidden':'true'});
        icon.append(svgEl('rect',{x:8,y:8,width:12,height:12,rx:2}), svgEl('path',{d:'M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2'}));
        copy.append(icon);
        copy.addEventListener('click', async () => {
            copy.disabled = true;
            try {
                await navigator.clipboard.writeText(text);
                showCopyNotice(`Copied ${text}`);
            } catch {
                showCopyNotice('Copy unavailable. Select the connection details and copy them manually.');
            } finally { copy.disabled = false; }
        });
        line.append(value, copy); td.append(line);
    }
    if (username) td.append(el('span', username, 'small ssh-username'));
    return td;
}
function anydeskCell(row) {
    const td = el('td', null, 'anydesk');
    const address = typeof row.anydesk_address === 'string' ? row.anydesk_address.trim() : '';
    if (!address) { td.textContent = '—'; return td; }
    // Accept only an ID or alias, never a URL, command or extra arguments.
    const valid = /^(?:[0-9]{9,10}|[a-z0-9_.-]{1,25}@[a-z0-9_.-]{1,63})$/i.test(address);
    const updated = row.anydesk_updated_ts;
    const age = row.anydesk_age_seconds;
    const last = updated == null ? 'Verification time unknown' : `Last reported: ${time(updated)} · ${zone}`;
    const link = el(valid && !demoMode ? 'a' : 'span', address, 'anydesk-address');
    if (valid && !demoMode) {
        link.href = 'anydesk:' + address;
        link.title = `Open AnyDesk · ${last}`;
        link.setAttribute('aria-label', `Connect to ${row.computer_name} with AnyDesk, ${address}. ${last}`);
    } else {
        link.title = demoMode ? `Example address (demo only) · ${last}` : `Unrecognised AnyDesk address · ${last}`;
    }
    td.append(link);
    let warning = '';
    if (!valid) warning = 'Invalid address';
    else if (age == null) warning = 'Unverified';
    else if (age > 20 * 60) warning = `Last reported ${duration(age)} ago`;
    else if (age < -120) warning = 'Clock ahead';
    if (warning) td.append(el('span', warning, 'small anydesk-warning'));
    return td;
}
function drawTable() {
    const body = $('computers'); body.replaceChildren();
    if (!rows.length) { const tr = el('tr'), td = el('td', 'No computers have reported.'); td.colSpan = 10; tr.append(td); body.append(tr); }
    for (const r of rows) {
        const tr = el('tr'); tr.dataset.computerName = r.computer_name;
        if (r.computer_name === selected) tr.className = 'selected';
        const name = el('button', r.computer_name, 'name'); name.type = 'button';
        name.addEventListener('click', () => {
            choose(r.computer_name);
            const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            $('details').scrollIntoView({block: 'start', behavior: reducedMotion ? 'instant' : 'smooth'});
        });
        const nameCell = el('td');
        const nameLine = el('div', null, 'computer-name-line'); nameLine.append(name);
        if (!demoMode) {
            const edit = el('button', null, 'edit-description'); edit.type = 'button';
            edit.title = 'Edit description'; edit.setAttribute('aria-label', `Edit description for ${r.computer_name}`);
            const pencil = svgEl('svg', {viewBox:'0 0 24 24',width:14,height:14,fill:'none',stroke:'currentColor','stroke-width':1.8,'stroke-linecap':'round','stroke-linejoin':'round','aria-hidden':'true'});
            pencil.append(svgEl('path',{d:'M13.5 6.5l4 4M4 20l4.5-1 11-11a2.8 2.8 0 0 0-4-4l-11 11L4 20z'}));
            edit.append(pencil); edit.addEventListener('click', () => openEditor(r)); nameLine.append(edit);
        }
        nameCell.append(nameLine);
        if (typeof r.description === 'string' && r.description.trim()) {
            nameCell.append(el('span', r.description, 'small computer-description'));
        }
        const status = el('td'); status.append(el('span', labels[r.status] || 'Unknown', `status ${r.status}`));
        if (r.reasons.length) status.append(el('span', r.reasons.join('; '), 'small'));
        const cpu = el('td'); cpu.append(el('strong', r.cpu_percent == null ? '—' : `${fmt(r.cpu_percent)}%`));
        const last = el('td'); last.append(el('strong', duration(r.age_seconds)), el('span', time(r.ts, true), 'small'));
        tr.append(nameCell, ipAddressCell(r), anydeskCell(r), status, cpu,
            metric(r.memory_available_bytes,r.memory_total_bytes,r.ram_free_percent,'ram',r.ram_status),
            metric(r.disk_free_bytes,r.disk_total_bytes,r.disk_free_percent,'disk',r.disk_status),
            metric(r.swap_used_bytes,r.swap_total_bytes,r.swap_used_percent,'swap'),
            el('td',duration(r.uptime_seconds)),last); body.append(tr);
    }
}
async function request(params, signal) {
    const res = await fetch('?' + new URLSearchParams(params), {cache:'no-store', signal});
    const data = await res.json().catch(() => null);
    if (!res.ok || !data) throw new Error(data?.error || `Request failed (${res.status})`);
    return data;
}
function choose(name) {
    selected = name; $('computer').value = name;
    for (const tr of $('computers').rows) {
        tr.classList.toggle('selected', tr.dataset.computerName === selected);
    }
    loadHistory(true);
}
async function refresh() {
    if (busy || editing) return; busy = true; $('refresh').disabled = true;
    const version = editVersion;
    try {
        const data = await request({api:'overview'});
        if (editing || version !== editVersion) return;
        rows = data.computers; zone = data.timezone; demoMode = data.demo;
        $('demo').hidden = !data.demo; $('error').hidden = true;
        $('description-warning').textContent = data.description_warning || '';
        $('description-warning').hidden = !data.description_warning;
        const missing = rows.filter(r => r.status === 'missing').length;
        $('reporting').textContent = `${rows.length-missing} / ${rows.length}`;
        $('healthy').textContent = rows.filter(r => r.status === 'healthy').length;
        $('warnings').textContent = rows.filter(r => ['warning','critical'].includes(r.status)).length;
        $('missing').textContent = missing;
        $('updated').textContent = `Updated ${time(data.server_time)} · ${zone}`;
        const previous = selected;
        if (!rows.some(r => r.computer_name === selected)) selected = rows[0]?.computer_name || '';
        drawComputerSelect(); drawTable(); await loadHistory(previous !== selected);
    } catch (error) {
        $('error').textContent = `${error.message} Displayed values, if any, are from the last successful refresh.`;
        $('error').hidden = false;
    } finally { busy = false; $('refresh').disabled = false; }
}
function drawComputerSelect() {
    const select = $('computer'); select.replaceChildren();
    if (!rows.length) select.append(new Option('No computers', ''));
    for (const r of rows) {
        const description = typeof r.description === 'string' ? r.description.trim() : '';
        const label = description ? `${r.computer_name} — ${description}` : r.computer_name;
        select.append(new Option(label, r.computer_name));
    }
    select.disabled = !rows.length;
    select.value = selected;
}
function openEditor(row) {
    if (editing || demoMode) return;
    const previous = row.database_description ?? row.description ?? '';
    editing = {name: row.computer_name, previous};
    editVersion++;
    $('editor-computer').textContent = editing.name;
    $('editor-description').value = previous;
    $('editor-override').hidden = !row.description_overridden;
    $('editor-error').hidden = true;
    $('description-editor').showModal();
    $('editor-description').focus({preventScroll:true});
}
function closeEditor() {
    if (saving) return;
    const name = editing?.name;
    $('description-editor').close(); editing = null;
    // Restore focus without scrolling, including when a successful save rebuilt the table.
    const row = Array.from($('computers').rows).find(tr => tr.dataset.computerName === name);
    row?.querySelector('.edit-description')?.focus({preventScroll:true});
}
async function saveEditor(event) {
    event.preventDefault();
    if (!editing || saving) return;
    saving = true;
    const name = editing.name;
    $('editor-error').hidden = true;
    $('editor-save').disabled = $('editor-cancel').disabled = $('editor-description').disabled = true;
    try {
        const res = await fetch('?api=description', {
            method:'POST', mode:'same-origin', credentials:'same-origin', cache:'no-store',
            referrerPolicy:'same-origin',
            headers:{'Content-Type':'application/json','X-IDA-Health-Edit':'1'},
            body:JSON.stringify({computer_name:name,description:$('editor-description').value,
                previous_description:editing.previous})
        });
        const data = await res.json().catch(() => null);
        if (!res.ok || !data || data.computer_name !== name) throw new Error(data?.error || `Save failed (${res.status}).`);
        const row = rows.find(r => r.computer_name === name);
        if (row) {
            row.description = data.description;
            row.database_description = data.database_description;
            row.description_overridden = data.description_overridden;
        }
        drawComputerSelect(); drawTable();
        saving = false; closeEditor();
    } catch (error) {
        $('editor-error').textContent = error.message; $('editor-error').hidden = false;
    } finally {
        saving = false;
        $('editor-save').disabled = $('editor-cancel').disabled = $('editor-description').disabled = false;
    }
}
$('description-form').addEventListener('submit', saveEditor);
$('editor-cancel').addEventListener('click', closeEditor);
$('description-editor').addEventListener('cancel', event => {event.preventDefault(); closeEditor();});
const svgNS = 'http://www.w3.org/2000/svg';
function svgEl(tag, attrs, text) {
    const node = document.createElementNS(svgNS, tag);
    for (const [k,v] of Object.entries(attrs)) node.setAttribute(k,v);
    if (text != null) node.textContent = text;
    return node;
}
function chart(data, key, title, unit, aggregate) {
    const card = el('article', null, 'chart'); card.append(el('h3',title));
    const valid = data.points.filter(p => p[key] != null && Number.isFinite(p[key]));
    const last = valid.at(-1);
    card.append(el('div',last ? `${fmt(last[key])} ${unit}` : '—','value'),el('p',aggregate,'caption'));
    const W=620,H=205,L=61,R=15,T=12,B=35, pw=W-L-R, ph=H-T-B;
    if (!valid.length) {
        // Keep the same plot footprint when the selected range has no data.
        const svg = svgEl('svg', {viewBox:`0 0 ${W} ${H}`,role:'img','aria-label':`${title}: no measurements`});
        svg.append(svgEl('text',{x:W/2,y:H/2,'text-anchor':'middle',class:'axis'},'No measurements in this range.'));
        card.append(svg,el('p','','readout'));
        return card;
    }
    const vals=valid.map(p=>p[key]); let lo=Math.min(...vals),hi=Math.max(...vals);
    if (key === 'cpu') {lo=0;hi=100;} else {const pad=Math.max((hi-lo)*0.12,hi*0.015,0.01);lo=Math.max(0,lo-pad);hi+=pad;}
    const x=t=>L+Math.max(0,Math.min(1,(t-data.start)/(data.end-data.start)))*pw;
    const y=v=>T+(1-(v-lo)/(hi-lo))*ph;
    const svg=svgEl('svg',{viewBox:`0 0 ${W} ${H}`,role:'img','aria-label':`${title} over selected period`});
    for(let i=0;i<=4;i++){const v=lo+(hi-lo)*i/4, yy=y(v);svg.append(svgEl('line',{x1:L,x2:W-R,y1:yy,y2:yy,class:'gridline'}),svgEl('text',{x:L-7,y:yy+3,'text-anchor':'end',class:'axis'},fmt(v,2)));}
    for(let i=0;i<=4;i++){const t=data.start+(data.end-data.start)*i/4;svg.append(svgEl('text',{x:x(t),y:H-11,'text-anchor':i===0?'start':i===4?'end':'middle',class:'axis'},time(t,true)));}
    let path='',prev=null,segmentLength=0,segmentStart=null;
    function finishSegment(){if(segmentLength===1)svg.append(svgEl('circle',{cx:x(segmentStart.ts),cy:y(segmentStart[key]),r:2.6,class:'point'}));}
    for(const p of data.points){
        if(p[key]==null || !Number.isFinite(p[key])){finishSegment();prev=null;segmentLength=0;continue;}
        if(prev===null || p.ts-prev>data.bucket*1.5){finishSegment();path+=`M${x(p.ts)},${y(p[key])}`;segmentLength=1;segmentStart=p;}
        else{path+=` L${x(p.ts)},${y(p[key])}`;segmentLength++;}prev=p.ts;
    }
    finishSegment(); svg.append(svgEl('path',{d:path,class:'trace'}));
    const cursor=svgEl('line',{x1:L,x2:L,y1:T,y2:H-B,class:'cursor',visibility:'hidden'});svg.append(cursor);
    const readout=el('p','Hover over the plot for a value.','readout');
    svg.addEventListener('pointermove',e=>{
        const pt=svg.createSVGPoint();pt.x=e.clientX;pt.y=e.clientY;const local=pt.matrixTransform(svg.getScreenCTM().inverse());
        const t=data.start+(local.x-L)/pw*(data.end-data.start);
        const near=valid.reduce((a,b)=>Math.abs(a.ts-t)<Math.abs(b.ts-t)?a:b);
        if(local.x<L || local.x>W-R || Math.abs(near.ts-t)>data.bucket*1.5){cursor.setAttribute('visibility','hidden');readout.textContent='No sample near this time.';return;}
        cursor.setAttribute('x1',x(near.ts));cursor.setAttribute('x2',x(near.ts));cursor.setAttribute('visibility','visible');
        readout.textContent=`${time(near.ts)} · ${fmt(near[key],2)} ${unit}`;
    });
    svg.addEventListener('pointerleave',()=>{cursor.setAttribute('visibility','hidden');readout.textContent='Hover over the plot for a value.';});
    card.append(svg,readout);return card;
}
async function loadHistory(selectionChanged = false) {
    historyRequest?.abort(); $('history-error').hidden = true;
    const charts = $('charts');
    const note = $('history-note');
    const name = selected, range = $('range').value;
    if (!name) {
        historyRequest = null; charts.removeAttribute('aria-busy');
        charts.replaceChildren(el('p','No computer selected.','empty'));
        note.textContent = 'Select a computer to explore its measurements.';
        return;
    }
    // Keep existing charts mounted while loading so the page does not collapse.
    const hasPlots = charts.querySelector('.chart') !== null;
    charts.setAttribute('aria-busy','true');
    if (selectionChanged || !hasPlots) {
        note.textContent = hasPlots ? 'Loading history… Previous plots shown.' : 'Loading history…';
    }
    const controller = new AbortController(); historyRequest = controller;
    try {
        const data = await request({api:'history',computer:name,range},controller.signal);
        if (controller.signal.aborted) return;
        const nextCharts = [chart(data,'cpu','CPU utilisation','%','Mean per bucket'),
            chart(data,'ram','Available RAM','GiB','Minimum per bucket'),
            chart(data,'disk','Free disk space','GiB','Minimum per bucket'),
            chart(data,'swap','Swap used','GiB','Maximum per bucket')];
        charts.replaceChildren(...nextCharts);
        note.textContent = `${name} · ${data.bucket/60}-min buckets · ${zone}`;
    } catch (e) {
        if (controller.signal.aborted || e.name === 'AbortError') return;
        note.textContent = hasPlots ? 'History unavailable. Previous plots shown.' : 'History unavailable.';
        $('history-error').textContent = 'History could not be loaded.'; $('history-error').hidden = false;
    } finally {
        if (historyRequest === controller) {
            historyRequest = null; charts.removeAttribute('aria-busy');
        }
    }
}
$('refresh').addEventListener('click',refresh);$('computer').addEventListener('change',e=>choose(e.target.value));$('range').addEventListener('change',()=>loadHistory(true));refresh();setInterval(refresh,60000);
