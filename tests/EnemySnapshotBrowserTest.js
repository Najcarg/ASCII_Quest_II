"use strict";
// Local Chromium and synthetic PHP repository/template only. No authenticated app.
const {spawn,execFileSync}=require("node:child_process");
const fs=require("node:fs"),os=require("node:os"),path=require("node:path"),assert=require("node:assert/strict");
const root=path.resolve(__dirname,".."),output=process.argv[2]||fs.mkdtempSync(path.join(os.tmpdir(),"enemy-snapshot-browser-"));
fs.mkdirSync(output,{recursive:true});
const html=path.join(output,"fight.html");
fs.writeFileSync(html,execFileSync("php",[path.join(__dirname,"fixtures/task36a_game.php"),root]));
const profile=fs.mkdtempSync(path.join(os.tmpdir(),"enemy-snapshot-chromium-"));
const browser=spawn(process.env.CHROMIUM||"chromium",["--headless","--no-sandbox","--disable-gpu","--allow-file-access-from-files","--remote-debugging-port=0",`--user-data-dir=${profile}`,"about:blank"],{stdio:["ignore","ignore","pipe"]});
let socket,id=0;const pending=new Map(),requests=[];
function command(method,params={}) { return new Promise((resolve,reject)=>{const n=++id;const timer=setTimeout(()=>{pending.delete(n);reject(Error("CDP timeout"));},15000);pending.set(n,{resolve,reject,timer});socket.send(JSON.stringify({id:n,method,params}));}); }
async function evaluate(expression) { const r=await command("Runtime.evaluate",{expression,returnByValue:true});if(r.exceptionDetails)throw Error(JSON.stringify(r.exceptionDetails));return r.result.value; }
(async()=>{
    const endpoint=await new Promise((resolve,reject)=>{let text="";browser.stderr.on("data",d=>{text+=d;const m=text.match(/DevTools listening on (ws:\/\/[^\s]+)/);if(m)resolve(m[1]);});browser.on("error",reject);browser.on("exit",c=>reject(Error("Chromium exited "+c)));});
    const targets=await(await fetch(`http://127.0.0.1:${new URL(endpoint).port}/json`)).json();
    socket=new WebSocket(targets.find(t=>t.type==="page").webSocketDebuggerUrl);await new Promise(r=>socket.onopen=r);
    socket.onmessage=({data})=>{const m=JSON.parse(data);if(m.method==="Network.requestWillBeSent"&&/\.php(?:\?|$)/.test(m.params.request.url))requests.push(m.params.request.url);const p=pending.get(m.id);if(!p)return;pending.delete(m.id);clearTimeout(p.timer);m.error?p.reject(Error(JSON.stringify(m.error))):p.resolve(m.result);};
    await command("Page.enable");await command("Network.enable");
    await command("Page.navigate",{url:`file://${html}`});
    for(let n=0;n<100;n++){if(await evaluate("!!document.getElementById('combatEnemyName')"))break;await new Promise(r=>setTimeout(r,25));}
    const name='<Old & Brute><img src=x>';
    assert.deepEqual(await evaluate("[document.getElementById('combatEnemyName').textContent,document.getElementById('combatVictoryEnemyName').textContent]"),[name,name]);
    assert.equal(await evaluate("document.querySelectorAll('#combatEnemyName img,#combatVictoryEnemyName img').length"),0);
    // Fixture strips combat script to prohibit polling. Load it after disabling auto-init.
    await evaluate("window.__fight=ASCII_QUEST_STATE.combat;ASCII_QUEST_STATE.mode='exploration'");
    await evaluate(fs.readFileSync(path.join(root,"ascii-quest/js/combat_hud.js"),"utf8"));
    await evaluate("__fight.enemy.name='<Updated & Enemy><svg onload=bad()>';ASCIIQuestCombatHud.renderCombatHud(document,__fight,{},Date.parse(__fight.server_observed_at))");
    assert.deepEqual(await evaluate("[document.getElementById('combatEnemyName').textContent,document.getElementById('combatVictoryEnemyName').textContent]"),['<Updated & Enemy><svg onload=bad()>','<Updated & Enemy><svg onload=bad()>']);
    assert.equal(await evaluate("document.getElementById('combatVictoryPanel').hidden"),false);
    assert.equal(await evaluate("document.querySelectorAll('#combatEnemyName svg,#combatVictoryEnemyName svg').length"),0);
    assert.deepEqual(requests,[]);
    const result={passed:3,checks:["escaped server-rendered persisted identity","literal identity updates and victory visibility","zero PHP/network application requests"],production:false,database:false};
    fs.writeFileSync(path.join(output,"result.json"),JSON.stringify(result,null,2));
    console.log("Enemy snapshot browser PASS:3 checks; local synthetic template only. Evidence: "+output);
})().catch(e=>{console.error(e);process.exitCode=1;}).finally(()=>{socket?.close();browser.kill();});
