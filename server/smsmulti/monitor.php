<?php
require_once __DIR__.'/common.php';
gateway_require_admin();
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Device monitor</title>
<style>body{font:16px system-ui,sans-serif;margin:2rem auto;padding:0 1rem;max-width:64rem;color:#172033}nav{display:flex;gap:1rem;align-items:center}.devices{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1rem}.card{border:1px solid #ccd3de;border-radius:.7rem;padding:1rem}.status{font-weight:700}.online{color:#12633b}.offline{color:#9b1c1c}.muted{color:#586477;font-size:.9rem}.stats{display:flex;gap:.75rem;flex-wrap:wrap;font-size:.85rem;margin-top:.5rem}.pill{background:#f1f4f8;padding:.2rem .55rem;border-radius:999px}</style></head>
<body><nav><a href="sendsms.php">Queue SMS</a><a href="devices.php">Devices &amp; API Keys</a><form method="post" action="logout.php"><input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>"><button type="submit">Sign out</button></form></nav>
<h1>Device monitor</h1><p class="muted">Device IDs are shortened here. Auto-refreshes every 5 seconds.</p><div class="devices" id="devices" aria-live="polite"></div><p id="error" role="alert" class="muted"></p>
<script>
const list=document.getElementById('devices');
const errorBox=document.getElementById('error');
async function refreshDevices(){
  try{
    const response=await fetch('device.php',{cache:'no-store',credentials:'same-origin',headers:{'Accept':'application/json'}});
    if(!response.ok) throw new Error('Device list unavailable. Sign in again if your session expired.');
    const devices=await response.json();
    list.replaceChildren();
    for(const device of devices){
      const card=document.createElement('article'); card.className='card';
      const title=document.createElement('h2'); title.style.margin='0 0 .4rem'; title.textContent=(device.label || 'Unnamed device')+' (#'+device.id+')';
      const id=document.createElement('p'); id.className='muted'; id.textContent=device.device_id ? 'Device ID: '+device.device_id.slice(0,8)+'…' : 'Not paired yet';
      const status=document.createElement('p'); const online=Boolean(device.active && device.last_seen && Date.now()/1000-device.last_seen<30);
      status.className='status '+(online?'online':'offline'); status.textContent=online?'Online':(device.active?'Offline':'Revoked');
      const meta=document.createElement('p'); meta.className='muted';
      const parts=[];
      if(device.last_seen) parts.push('Seen: '+new Date(device.last_seen*1000).toLocaleTimeString());
      else parts.push('No heartbeat yet');
      if(device.battery_level !== null && device.battery_level !== undefined) parts.push('Battery: '+device.battery_level+'%');
      if(device.app_version) parts.push('v'+device.app_version);
      meta.textContent=parts.join(' · ');
      const stats=document.createElement('div'); stats.className='stats';
      for(const [lbl,val] of [['Pending',device.pending_count||0],['Sent',device.sent_count||0],['Failed',device.failed_count||0]]){
        const p=document.createElement('span'); p.className='pill'; p.textContent=lbl+': '+val; stats.appendChild(p);
      }
      card.append(title,id,status,meta,stats); list.appendChild(card);
    }
    errorBox.textContent='';
  }catch(error){errorBox.textContent=error.message || 'Unable to load devices.';}
}
refreshDevices(); setInterval(refreshDevices,5000);
</script></body></html>
