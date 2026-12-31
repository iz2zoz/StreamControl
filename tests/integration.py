"""HTTP test end-to-end con database di test vuoto. Avviare solo in loopback."""
import base64, hashlib, hmac, http.client, json, os, re, struct, time
from http.cookies import SimpleCookie
from urllib.parse import urlencode
from pathlib import Path

HOST = "127.0.0.1"
PORT = int(os.getenv("SC_TEST_PORT", "8089"))
SETUP_KEY = os.getenv("SC_TEST_SETUP_KEY", "")
WIZARD = os.getenv("SC_TEST_SETUP_MODE") == "wizard"
EMAIL = "test@streamcontrol.invalid"
PASSWORD = "Test suite password 0.1!"

def code(secret, counter=None):
    if counter is None: counter = int(time.time()) // 30
    digest = hmac.new(base64.b32decode(secret), struct.pack(">Q", counter), hashlib.sha1).digest()
    off = digest[-1] & 15
    return f"{(struct.unpack('>I', digest[off:off+4])[0] & 0x7fffffff) % 1000000:06d}"

class Client:
    def __init__(self): self.cookie = ""
    def req(self, path, status, *, form=None, body=None, token=None, tls=True, method=None, cron=None, binary=False, multipart=None):
        headers = {}
        if tls: headers["X-SC-Test-TLS"] = "yes" # SOLO router CI, non simula TLS reale
        if self.cookie: headers["Cookie"] = self.cookie
        if token: headers["X-StreamControl-Token"] = token
        if cron: headers["X-StreamControl-Cron"] = cron
        if multipart is not None:
            data,ctype=multipart; headers["Content-Type"]=ctype
        elif form is not None:
            data = urlencode(form); headers["Content-Type"]="application/x-www-form-urlencoded"
        elif body is not None:
            data=json.dumps(body); headers["Content-Type"]="application/json"
        else: data=None
        conn=http.client.HTTPConnection(HOST,PORT,timeout=10)
        conn.request(method or ("POST" if data is not None else "GET"),path,data,headers)
        r=conn.getresponse(); raw=r.read(); text=raw.decode("utf-8",errors="replace")
        for key,value in r.getheaders():
            if key.lower()=="set-cookie":
                cookies=SimpleCookie(); cookies.load(value)
                if "streamcontrol_session" in cookies:
                    self.cookie="streamcontrol_session="+cookies["streamcontrol_session"].value
                    if cookies["streamcontrol_session"].value: assert cookies["streamcontrol_session"]["secure"]
        conn.close()
        # For HTML validation errors, include the application notice, not just the page header.
        # This is a loopback-only test fixture; never dump complete pages (which may contain secrets).
        if r.status != status:
            notice = re.search(r'<p class="notice(?: error)?"[^>]*>(.*?)</p>', text, re.S)
            detail = notice.group(1).strip()[:300] if notice else text[:300]
            raise AssertionError(f"{path}: expected {status}, got {r.status} ({detail})")
        return raw if binary else text
    def csrf(self,path="/index.php"):
        html=self.req(path,200)
        return re.search(r'name="csrf" value="([a-f0-9]{64})"',html)[1],html

def require(test, name):
    assert test,name
    print("PASS:", name)

admin=Client()
admin.req("/index.php",403,tls=False)
if WIZARD:
    admin.req("/index.php",303)
    csrf,_=admin.csrf("/install.php")
    unauthorized=Client()
    othercsrf,_=unauthorized.csrf("/install.php")
    params={"action":"database","csrf":othercsrf,"db_host":"127.0.0.1","db_port":"3306",
            "db_name":"streamcontrol_test","db_user":"sc_test","db_password":"ci-only-user-password",
            "base_url":"https://127.0.0.1:8089","timezone":"Europe/Rome"}
    unauthorized.req("/install.php",200,form=params)
    require(not Path("webapp/private/config.php").exists(),"database form protected before activation")
    proof=admin.req("/install.php",200,form={"action":"download","csrf":csrf}).strip()
    require(bool(re.fullmatch(r"[a-f0-9]{64}",proof)),"one-time authorization download")
    proof_path=Path("webapp/private") / ("sc-install-"+proof+".key")
    proof_path.write_text(proof+"\n")
    try:
        unauthorized.req("/install.php",200,form={"action":"activate","csrf":othercsrf})
        require(proof_path.exists(),"another session cannot consume proof")
        admin.req("/install.php",303,form={"action":"activate","csrf":csrf})
        require(not proof_path.exists(),"proof consumed")
        csrf,_=admin.csrf("/install.php")
        params["csrf"]=csrf
        admin.req("/install.php",200,form=dict(params,db_host="127.0.0.1;dbname=bad"))
        require(not Path("webapp/private/config.php").exists(),"invalid DSN rejected")
        admin.req("/install.php",303,form=params)
        require(Path("webapp/private/config.php").exists(),"wizard wrote private config")
        unauthorized.req("/install.php",404)
        csrf,_=admin.csrf("/setup.php")
        admin.req("/setup.php",303,form={"action":"unlock","csrf":csrf})
    finally:
        proof_path.unlink(missing_ok=True)
else:
    csrf,_=admin.csrf("/setup.php")
    admin.req("/setup.php",403,form={"action":"unlock","setup_key":SETUP_KEY,"csrf":"wrong"})
    admin.req("/setup.php",303,form={"action":"unlock","setup_key":SETUP_KEY,"csrf":csrf})
csrf,html=admin.csrf("/setup.php")
secret=re.search(r'<pre class="secret">([A-Z2-7]{32})</pre>',html)[1]
require("totp-qr.js" in html and 'id="totp-qr"' in html,"local MFA QR present")
counter=int(time.time())//30
html=admin.req("/setup.php",200,form={"action":"create","csrf":csrf,"email":EMAIL,"password":PASSWORD,"confirm":PASSWORD,"otp":code(secret,counter)})
recovery=re.findall(r"[a-f0-9]{8}(?:-[a-f0-9]{8}){3}",html)
require(len(recovery)==10,"setup + 10 recovery codes")
admin.req("/setup.php",404)
if WIZARD:
    config=Path("webapp/private/config.php").read_text()
    require("'setup_enabled' => false" in config and "'setup_key' => ''" in config,"wizard locked automatically")
csrf,_=admin.csrf()
admin.req("/index.php",200,form={"action":"login","csrf":csrf,"email":EMAIL,"password":PASSWORD,"otp":"bad"})
# Login using the next time step, permissible within the +/- 1 window and not reused by setup.
admin.req("/index.php",303,form={"action":"login","csrf":csrf,"email":EMAIL,"password":PASSWORD,"otp":code(secret,counter+1)})
csrf,html=admin.csrf()
require("Regie di streaming" in html,"MFA login")
# 0.12.2: shared navigation, role filtering and authenticated read-only badge.
require('data-nav-group="setup"' in html and 'data-nav-toggle' in html and 'href="index.php" aria-current="page"' in html,"admin navigation with active dashboard")
require('name="action" value="logout"' in html and 'class="nav-logout"' in html,"logout preserved in account menu")
Client().req("/navigation_status.php",401)
admin.req("/navigation_status.php",405,form={"action":"scan"})
badge_state=json.loads(admin.req("/navigation_status.php",200))
require(isinstance(badge_state["open"],int) and badge_state["open"]>=0,"authenticated incident count")

admin.req("/index.php",403,form={"action":"pair","csrf":"bad","label":"A"})
admin.req("/index.php",303,form={"action":"pair","csrf":csrf,"label":"Regia <test>"})
csrf,html=admin.csrf("/system_setup.php?tab=regie")
pair=re.search(r'<pre class="secret">([a-f0-9]{64})</pre>',html)[1]
require("Regia &lt;test&gt;" in html,"escaping pairing label")
agent=Client()
payload={"pairing_code":pair,"hostname":"TEST-PC","agent_version":"0.1.0"}
r=json.loads(agent.req("/api.php?action=pair",201,body=payload))
agent.req("/api.php?action=pair",401,body=payload)
require(len(r["token"])==64,"pairing is single-use")
beat={"agent_id":r["agent_id"],"hostname":"TEST-PC","agent_version":"0.1.0"}
agent.req("/api.php?action=heartbeat",405)
agent.req("/api.php?action=heartbeat",401,body=beat)
agent.req("/api.php?action=heartbeat",200,body=beat,token=r["token"])
csrf,html=admin.csrf()
require("TEST-PC" in html and "Regia &lt;test&gt;" in html and "badge online" in html,"heartbeat reflected in dashboard")
admin.req("/index.php",303,form={"action":"revoke","csrf":csrf,"id":r["agent_id"]})
agent.req("/api.php?action=heartbeat",401,body=beat,token=r["token"])
csrf,html=admin.csrf()
require("badge revoked" in html,"revocation invalidates token")
admin.req("/index.php",303,form={"action":"logout","csrf":csrf})
csrf,_=admin.csrf()
html=admin.req("/index.php",200,form={"action":"login","csrf":csrf,"email":EMAIL,"password":PASSWORD,"otp":code(secret,counter+1)})
require("Credenziali o secondo fattore non validi" in html,"TOTP replay denied")
admin.req("/index.php",303,form={"action":"login","csrf":csrf,"email":EMAIL,"password":PASSWORD,"otp":recovery[0]})
csrf,_=admin.csrf()
admin.req("/index.php",303,form={"action":"logout","csrf":csrf})
csrf,_=admin.csrf()
html=admin.req("/index.php",200,form={"action":"login","csrf":csrf,"email":EMAIL,"password":PASSWORD,"otp":recovery[0]})
require("Credenziali o secondo fattore non validi" in html,"recovery code single-use")
print("PASS: integration suite")

# Account lifecycle, including actual server-side authorization checks.
def login(client,email,password,otp):
    c,_=client.csrf()
    client.req("/index.php",303,form={"action":"login","csrf":c,"email":email,"password":password,"otp":otp})
def submit(client,path,action,expected=303,**values):
    c,_=client.csrf(path)
    return client.req(path,expected,form={"csrf":c,"action":action,**values})

login(admin,EMAIL,PASSWORD,recovery[1])
submit(admin,"/users.php","unlock",current_password=PASSWORD,current_otp=recovery[2])
viewer_email="viewer@streamcontrol.invalid"
submit(admin,"/users.php","invite",email=viewer_email,role="viewer")
_,html=admin.csrf("/users.php")
invite=re.search(r'<pre class="secret">([a-f0-9]{64})</pre>',html)[1]
viewer=Client()
submit(viewer,"/enroll.php","unlock",code=invite)
_,html=viewer.csrf("/enroll.php")
vsecret=re.search(r'<pre class="secret" data-totp-secret>([A-Z2-7]{32})</pre>',html)[1]
vcount=int(time.time())//30
html=submit(viewer,"/enroll.php","complete",expected=200,password=PASSWORD,confirm=PASSWORD,otp=code(vsecret,vcount))
vcodes=re.findall(r"[a-f0-9]{8}(?:-[a-f0-9]{8}){3}",html)
require(len(vcodes)==10,"viewer invited with own MFA")
replay=Client()
html=submit(replay,"/enroll.php","unlock",expected=200,code=invite)
require("Codice non valido" in html,"invite single-use")
login(viewer,viewer_email,PASSWORD,vcodes[0])
_,viewer_menu=viewer.csrf()
require('data-nav-group="setup"' not in viewer_menu and 'href="users.php"' not in viewer_menu and 'href="account.php"' in viewer_menu,"viewer navigation hides setup and retains account")
require(isinstance(json.loads(viewer.req("/navigation_status.php",200))["open"],int),"viewer may read global incident count")

viewer.req("/users.php",403)
viewer.req("/pairings.php",403)
viewer.req("/system_setup.php?tab=regie",403)
viewer.req("/system_setup.php?tab=youtube",403)
viewer.req("/index.php?view=audit",403)
c,_=viewer.csrf()
viewer.req("/index.php",403,form={"csrf":c,"action":"pair","label":"Viewer must not pair"})
require("Accesso in consultazione" in viewer.req("/index.php",200),"viewer read-only authorization")
new_password="New user password 0.1.2!"
html=submit(viewer,"/account.php","password",expected=200,current_password=PASSWORD,current_otp=vcodes[1],new_password=new_password,confirm=new_password)
require("Password aggiornata" in html,"self-service password change")
# Locate target row ID from admin form, scoped to the viewer row.
_,html=admin.csrf("/users.php")
row=next(r for r in re.findall(r"<tr>.*?</tr>",html,re.S) if viewer_email in r)
uid=re.search(r'name="id" value="([0-9]+)"',row)[1]
submit(admin,"/users.php","reset",id=uid)
_,html=admin.csrf("/users.php")
reset=re.search(r'<pre class="secret">([a-f0-9]{64})</pre>',html)[1]
require("Accedi a StreamControl" in viewer.req("/index.php",200),"admin reset invalidates existing session")
c,_=viewer.csrf()
html=viewer.req("/index.php",200,form={"csrf":c,"action":"login","email":viewer_email,"password":new_password,"otp":vcodes[2]})
require("Credenziali o secondo fattore non validi" in html,"old credentials blocked immediately")
submit(viewer,"/enroll.php","unlock",code=reset)
_,html=viewer.csrf("/enroll.php")
new_secret=re.search(r'<pre class="secret" data-totp-secret>([A-Z2-7]{32})</pre>',html)[1]
html=submit(viewer,"/enroll.php","complete",expected=200,password=PASSWORD,confirm=PASSWORD,otp=code(new_secret))
new_codes=re.findall(r"[a-f0-9]{8}(?:-[a-f0-9]{8}){3}",html)
require(len(new_codes)==10,"reset completes with new password and MFA")
login(viewer,viewer_email,PASSWORD,new_codes[0])
submit(admin,"/users.php","role",id=uid,role="operator")
require("Accedi a StreamControl" in viewer.req("/index.php",200),"role change invalidates old session")
login(viewer,viewer_email,PASSWORD,new_codes[1])
require("Setup sistema" in viewer.req("/index.php",200),"operator access to system setup")
require("Nuova postazione" in viewer.req("/system_setup.php?tab=regie",200),"operator may pair stations")
op_setup=viewer.req("/system_setup.php?tab=youtube",200)
require('name="client_secret"' not in op_setup,"operator cannot edit OAuth credentials")
submit(viewer,"/system_setup.php?tab=youtube","settings",expected=403,client_id="fixture.apps.googleusercontent.com",client_secret="fixture-secret")
submit(viewer,"/system_setup.php?tab=cron","cron_key",expected=403)
viewer.req("/users.php",403)
submit(admin,"/users.php","disable",id=uid)
require("Accedi a StreamControl" in viewer.req("/index.php",200),"disabled account session revoked")
print("PASS: user lifecycle and authorization")

# Owner recovery is separate from the public invite flow and requires host access.
owner=Client()
owner_csrf,_=owner.csrf("/recover.php")
proof=owner.req("/recover.php",200,form={"csrf":owner_csrf,"action":"download"}).strip()
require(bool(re.fullmatch(r"[a-f0-9]{64}",proof)),"recovery proof is random token")
html=submit(owner,"/recover.php","recover",expected=200,email=EMAIL)
require("File di autorizzazione mancante" in html,"email alone cannot reset owner")
proof_path=Path("webapp/private")/("sc-recover-"+proof+".key")
proof_path.write_text(proof+"\n")
try:
    unrelated=Client()
    html=submit(unrelated,"/recover.php","recover",expected=200,email=EMAIL)
    require(proof_path.exists(),"another session cannot consume recovery file")
    html=submit(owner,"/recover.php","recover",expected=200,email=EMAIL)
    owner_reset=re.search(r'<pre class="secret">([a-f0-9]{64})</pre>',html)[1]
    require(not proof_path.exists(),"owner recovery proof consumed")
    require("Accedi a StreamControl" in admin.req("/index.php",200),"owner sessions invalidated")
    submit(owner,"/enroll.php","unlock",code=owner_reset)
    _,html=owner.csrf("/enroll.php")
    secret=re.search(r'<pre class="secret" data-totp-secret>([A-Z2-7]{32})</pre>',html)[1]
    html=submit(owner,"/enroll.php","complete",expected=200,password=PASSWORD,confirm=PASSWORD,otp=code(secret))
    codes=re.findall(r"[a-f0-9]{8}(?:-[a-f0-9]{8}){3}",html)
    login(owner,EMAIL,PASSWORD,codes[0])
    owner.req("/users.php",200)
    require(len(codes)==10,"recovered owner remains administrator")
finally:
    proof_path.unlink(missing_ok=True)

# OBS control protocol: an old agent remains compatible; a remote-enabled
# agent claims a command only once. The result is idempotent and agent-bound.
def create_regia(label):
    submit(owner,"/index.php","pair",label=label)
    _,html=owner.csrf("/system_setup.php?tab=regie")
    pairing=re.search(r'<pre class="secret">([a-f0-9]{64})</pre>',html)[1]
    client=Client()
    info=json.loads(client.req("/api.php?action=pair",201,body={"pairing_code":pairing,"hostname":label,"agent_version":"0.2.0"}))
    return client,info

obs_agent,obs_info=create_regia("OBS-TEST")
other_agent,other_info=create_regia("OTHER-OBS")
obs_url="/obs.php?agent="+obs_info["agent_id"]

def obs_beat(client,info,state="ready",enabled=True,recording=False,safe=True,result=None):
    snapshot={"state":state,"recording":recording,"safe_to_close":safe,"remote_enabled":enabled}
    payload={"agent_id":info["agent_id"],"hostname":"OBS-TEST","agent_version":"0.2.0","obs":snapshot}
    if result is not None: payload["obs_result"]=result
    return json.loads(client.req("/api.php?action=heartbeat",200,body=payload,token=info["token"]))

# Read-only users may inspect a regia but not post actions.
submit(owner,"/users.php","unlock",current_password=PASSWORD,current_otp=codes[1])
submit(owner,"/users.php","enable",id=uid)
submit(owner,"/users.php","role",id=uid,role="viewer")
login(viewer,viewer_email,PASSWORD,new_codes[2])
require("Stato OBS" in viewer.req(obs_url,200),"viewer may view OBS status")
submit(viewer,obs_url,"start_stream",expected=403)
obs_beat(obs_agent,obs_info,enabled=False)
html=submit(owner,obs_url,"start_stream",expected=200)
require("Comando non disponibile" in html,"local consent required")
obs_beat(obs_agent,obs_info,recording=True,safe=False)
html=submit(owner,obs_url,"close",expected=200)
require("Comando non disponibile" in html,"close blocked during recording")
obs_beat(obs_agent,obs_info)
submit(owner,obs_url,"start_stream")
html=submit(owner,obs_url,"start_stream",expected=200)
require("già presente un comando" in html,"only one outstanding command")
require(obs_beat(other_agent,other_info)["obs_command"] is None,"command scoped to target agent")
cmd=obs_beat(obs_agent,obs_info)["obs_command"]
require(cmd["action"]=="start_stream","fixed OBS command delivered")
require(obs_beat(obs_agent,obs_info)["obs_command"] is None,"command not redelivered")
res={"id":cmd["id"],"outcome":"success","result_code":"verified"}
obs_beat(other_agent,other_info,result=res)
require("Inviato all" in owner.req(obs_url,200),"other agent cannot acknowledge command")
ack=obs_beat(obs_agent,obs_info,state="streaming",safe=False,result=res)
require(ack["obs_result_ack"]==cmd["id"],"command receipt acknowledged")
require(obs_beat(obs_agent,obs_info,state="streaming",safe=False,result=res)["obs_result_ack"]==cmd["id"],"result retry accepted")
require("Completato" in owner.req(obs_url,200),"verified result visible")
# Disable local consent before dispatch: queued command must be canceled.
submit(owner,obs_url,"stop_stream")
require(obs_beat(obs_agent,obs_info,state="streaming",safe=False,enabled=False)["obs_command"] is None,"withdrawn consent cancels queued command")
require("Annullato" in owner.req(obs_url,200),"cancellation visible")
print("PASS: OBS telemetry, role check, local consent, close safety, target scope, one-time dispatch and idempotent result")

# Version 0.2.1: optional catalog/telemetry, profile and collection selection.
def details_beat(client,info,details=None,state="ready",enabled=True,safe=True,recording=False,result=None,expected=200):
    payload={"agent_id":info["agent_id"],"hostname":"OBS-TEST","agent_version":"0.2.1",
             "obs":{"state":state,"recording":recording,"safe_to_close":safe,"remote_enabled":enabled},
             "obs_details":details}
    if result is not None: payload["obs_result"]=result
    response=client.req("/api.php?action=heartbeat",expected,body=payload,token=info["token"])
    return json.loads(response)

details={"selection_enabled":True,"profile":"HD","profiles":["HD","UHD <test>"],
         "collection":"Messa","collections":["Messa","Concerto"],"stream_kbps":6400,
         "up_kbps":7250,"down_kbps":1250,"nic":"Ethernet","fps":50,"cpu_pct":20,
         "stream_skipped_delta":0,"congestion_pct":1}
require(details_beat(obs_agent,obs_info,details=details)["obs_details_version"]==1,"details capability negotiated")
html=owner.req(obs_url,200)
require("UHD &lt;test&gt;" in html and "7,25 Mb/s" in html and "Telemetria istantanea" in html,"catalog escaped and telemetry visible")
require("7,25 Mb/s" in owner.req("/index.php",200),"network telemetry visible on dashboard")
submit(viewer,obs_url,"set_profile",target="UHD <test>",expected=403)
html=submit(owner,obs_url,"set_profile",target="Not in catalog",expected=200)
require("Comando non disponibile" in html,"reject profile outside catalog")
details_beat(obs_agent,obs_info,details={**details,"selection_enabled":False})
html=submit(owner,obs_url,"set_profile",target="UHD <test>",expected=200)
require("Comando non disponibile" in html,"selection consent required")
details_beat(obs_agent,obs_info,details=details,state="streaming",safe=False)
html=submit(owner,obs_url,"set_profile",target="UHD <test>",expected=200)
require("Comando non disponibile" in html,"profile change blocked during streaming")
details_beat(obs_agent,obs_info,details=details)
submit(owner,obs_url,"set_profile",target="UHD <test>")
# Catalog changes between queue and claim.
require(details_beat(obs_agent,obs_info,details={**details,"profiles":["HD"]})["obs_command"] is None,"catalog change cancels command")
details_beat(obs_agent,obs_info,details=details)
submit(owner,obs_url,"set_profile",target="UHD <test>")
change=details_beat(obs_agent,obs_info,details=details)["obs_command"]
require(change["action"]=="set_profile" and change["target"]=="UHD <test>","typed profile delivery")
require(details_beat(obs_agent,obs_info,details=details)["obs_command"] is None,"profile command not redelivered")
selected={**details,"profile":"UHD <test>"}
details_beat(obs_agent,obs_info,details=selected,result={"id":change["id"],"outcome":"success","result_code":"verified"})
submit(owner,obs_url,"set_collection",target="Concerto")
cmd=details_beat(obs_agent,obs_info,details=selected)["obs_command"]
require(cmd["action"]=="set_collection" and cmd["target"]=="Concerto","typed collection delivery")
details_beat(obs_agent,obs_info,details={**selected,"collection":"Concerto"},result={"id":cmd["id"],"outcome":"success","result_code":"verified"})
require("Concerto" in owner.req(obs_url,200),"updated collection visible")
details_beat(obs_agent,obs_info,details={**details,"up_kbps":-42},expected=400)
# Old agents still work without supplying a catalog; stale catalog is removed.
obs_beat(obs_agent,obs_info)
html=owner.req(obs_url,200)
require("Dati non disponibili o non aggiornati" in html,"old heartbeat invalidates details")
html=submit(owner,obs_url,"set_profile",target="HD",expected=200)
require("Comando non disponibile" in html,"no selection with legacy agent")
print("PASS: optional telemetry, escaped catalog, consent, live-output block, actual target and legacy compatibility")

# 0.2.2: an OBS catalog remains useful for planning but cannot authorize a command.
cached={"profiles":{"names":["Offline <profile>"],"observed_utc":time.strftime("%Y-%m-%dT%H:%M:%SZ",time.gmtime())}}
heartbeat={"agent_id":obs_info["agent_id"],"hostname":"OBS-TEST","agent_version":"0.2.2",
           "obs":{"state":"closed","recording":False,"safe_to_close":False,"remote_enabled":True},
           "obs_catalog":cached,"multiview_enabled":True}
obs_agent.req("/api.php?action=heartbeat",200,body=heartbeat,token=obs_info["token"])
html=owner.req(obs_url,200)
require("Catalogo memorizzato" in html and "Offline &lt;profile&gt;" in html,"catalog available with OBS closed")
html=submit(owner,obs_url,"set_profile",target="Offline <profile>",expected=200)
require("Comando non disponibile" in html,"cached profile cannot authorize command")
# No watcher: agent cannot upload frames for storage.
jpeg="/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABIMDRANCxIQDhAUExIVGywdGxgYGzYnKSAsQDlEQz85Pj1HUGZXR0thTT0+WXlaYWltcnNyRVV9hnxvhWZwcm7/2wBDARMUFBsXGzQdHTRuST5Jbm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm5ubm7/wAARCAASACADASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDMooorpOIKKKKACiiigAooooA//9k="
frame={"state":"ok","program_name":"PGM <test>","program_jpeg":jpeg,
       "preview_state":"off","preview_name":None,"preview_jpeg":None}
upload={"agent_id":obs_info["agent_id"],"frame":frame}
require(not json.loads(obs_agent.req("/api.php?action=multiview",200,body=upload,token=obs_info["token"]))["active"],"no watcher, no image retention")
Client().req("/multiview.php",303)
Client().req("/multiview_data.php",303,form={"csrf":"bad"})
viewer.req("/multiview_data.php",403,form={"csrf":"bad"})
vc,_=viewer.csrf("/multiview.php")
viewer.req("/multiview_data.php",200,form={"csrf":vc})
heartbeat["obs"]["state"]="ready";heartbeat["obs"]["safe_to_close"]=True
require(json.loads(obs_agent.req("/api.php?action=heartbeat",200,body=heartbeat,token=obs_info["token"]))["multiview_active"],"viewer lease enables capture")
obs_agent.req("/api.php?action=multiview",401,body=upload)
obs_agent.req("/api.php?action=multiview",400,body={**upload,"frame":{**frame,"program_jpeg":"not-jpeg"}},token=obs_info["token"])
require(json.loads(obs_agent.req("/api.php?action=multiview",200,body=upload,token=obs_info["token"]))["active"],"valid JPEG accepted")
wall=json.loads(viewer.req("/multiview_data.php",200,form={"csrf":vc}))
row=next(a for a in wall["regies"] if a["id"]==obs_info["agent_id"])
require(row["frame"]["program_jpeg"]==jpeg and row["frame"]["preview_state"]=="off","authorized viewer receives program and preview status")
heartbeat["multiview_enabled"]=False
obs_agent.req("/api.php?action=heartbeat",200,body=heartbeat,token=obs_info["token"])
wall=json.loads(viewer.req("/multiview_data.php",200,form={"csrf":vc}))
require(next(a for a in wall["regies"] if a["id"]==obs_info["agent_id"])["frame"] is None,"disabled consent clears frames")
require(not json.loads(obs_agent.req("/api.php?action=multiview",200,body=upload,token=obs_info["token"]))["active"],"disabled agent cannot upload")

# 0.5.0: remote switching during live, guarded by exact observed context.
switch_url="/switcher.php?agent="+obs_info["agent_id"]
sc,_=owner.csrf(switch_url)
vc,_=viewer.csrf(switch_url)
ctx={"collection":"Concerto","studio":True,"program":"Camera","preview":"RVM <test>","transition":"Fade"}
sw={"context":ctx,"stable":True,"scenes":["Camera","RVM <test>","Tappo"],"transitions":["Cut","Fade"]}
live={**details,"collection":"Concerto","switch_enabled":True,"switcher":sw}
def switch_beat(context=ctx,enabled=True,result=None,stable=True):
    payload={"agent_id":obs_info["agent_id"],"hostname":"OBS-TEST","agent_version":"0.5.0",
             "obs":{"state":"streaming","recording":False,"safe_to_close":False,"remote_enabled":True},
             "obs_details":{**live,"switch_enabled":enabled,"switcher":{**sw,"context":context,"stable":stable}}}
    if result: payload["obs_result"]=result
    return json.loads(obs_agent.req("/api.php?action=heartbeat",200,body=payload,token=obs_info["token"]))
def switch_req(client,csrf,action,expected=200,**fields):
    reply=client.req("/switcher_api.php",expected,form={"csrf":csrf,"agent":obs_info["agent_id"],"action":action,**fields})
    return json.loads(reply) if expected!=403 else reply
Client().req(switch_url,303)
Client().req("/switcher_api.php",303,form={"csrf":"bad","agent":obs_info["agent_id"],"action":"status"})
owner.req("/switcher_api.php",403,form={"csrf":"wrong","agent":obs_info["agent_id"],"action":"status"})
switch_beat()
require(switch_req(owner,sc,"status")["allowed"],"switcher owner controls on live OBS")
require(not switch_req(viewer,vc,"status")["allowed"],"viewer may inspect, not switch")
switch_req(viewer,vc,"take",403,target=ctx["preview"],context=json.dumps(ctx))
switch_req(owner,sc,"take",409,target="Camera",context=json.dumps(ctx))
switch_req(owner,sc,"set_program",409,target="Tappo",context=json.dumps(ctx))
switch_req(owner,sc,"set_preview",409,target="Non esiste",context=json.dumps(ctx))
switch_req(owner,sc,"take",409,target=ctx["preview"],context=json.dumps({**ctx,"collection":"Other"}))
switch_beat(enabled=False)
switch_req(owner,sc,"take",409,target=ctx["preview"],context=json.dumps(ctx))
switch_beat()
queued=switch_req(owner,sc,"take",target=ctx["preview"],context=json.dumps(ctx))
switch_req(owner,sc,"set_preview",409,target="Tappo",context=json.dumps(ctx))
require(obs_beat(other_agent,other_info)["obs_command"] is None,"switch command scoped to one agent")
changed={**ctx,"preview":"Tappo"}
require(switch_beat(changed)["obs_command"] is None,"ASS/local preview change cancels pending TAKE")
require(switch_req(owner,sc,"status",watch=queued["id"])["last"]["outcome"]=="canceled","changed context reported to operator")
switch_beat()
queued=switch_req(owner,sc,"take",target=ctx["preview"],context=json.dumps(ctx))
command=switch_beat()["obs_command"]
require(command["id"]==queued["id"] and command["action"]=="take" and command["target"]==ctx["preview"] and
        command["switch_context"]==ctx and time.time()-2<command["switch_expires_at"]<=time.time()+16,"TAKE typed with context and short deadline")
require(switch_beat()["obs_command"] is None,"TAKE never delivered twice")
after={**ctx,"program":ctx["preview"],"preview":ctx["program"]}
switch_beat(after,result={"id":command["id"],"outcome":"success","result_code":"verified"})
status=switch_req(owner,sc,"status",watch=command["id"])
require(status["last"]["outcome"]=="success" and status["switcher"]["context"]["program"]==ctx["preview"],"verified Program visible")
queued=switch_req(owner,sc,"set_transition",target="Cut",context=json.dumps(after))
switch_req(owner,sc,"cancel_command",command_id=queued["id"])
require(switch_beat(after)["obs_command"] is None,"cancel queued switch")
off={**ctx,"studio":False,"preview":None}
switch_beat(off,stable=False)
switch_req(owner,sc,"set_program",409,target="Tappo",context=json.dumps(off))
switch_beat(off)
queued=switch_req(owner,sc,"set_program",target="Tappo",context=json.dumps(off))
require(obs_beat(obs_agent,obs_info,state="streaming",safe=False)["obs_command"] is None,"older heartbeat cannot execute switch")
require(switch_req(owner,sc,"status",watch=queued["id"])["last"]["outcome"]=="canceled","legacy agent cancels queued switch")
print("PASS: live switcher permissions, exact context, expiry, dispatch once, cancel and verified result")

# 0.6.0: visibility is scoped to an exact scene item and output actions are
# gated separately from the permission to switch during scheduled streaming.
source={"scene":"Camera","id":7,"name":"Logo <test>","enabled":True}
preview_source={**source,"scene":ctx["preview"],"enabled":False}
def extended_beat(items=None,output=False,recording=False,record_enabled=True,result=None,state="streaming"):
    payload={"agent_id":obs_info["agent_id"],"hostname":"OBS-TEST","agent_version":"0.6.0",
             "obs":{"state":state,"recording":recording,"safe_to_close":state=="ready" and not recording,"remote_enabled":True},
             "obs_details":{**live,"switch_enabled":True,"source_enabled":True,"output_control":output,
                            "record_enabled":record_enabled,"switcher":{**sw,"items":items if items is not None else [source,preview_source]}}}
    if result:payload["obs_result"]=result
    return json.loads(obs_agent.req("/api.php?action=heartbeat",200,body=payload,token=obs_info["token"]))
def source_command(action,item,expected=200,client=owner,csrf=sc):
    return switch_req(client,csrf,action,expected,target=item["name"],context=json.dumps(ctx),source_item=json.dumps(item))
extended_beat()
status=switch_req(owner,sc,"status")
require(status["source_allowed"] and not any(status["outputs"].values()),"sources remain available but reserved output controls blocked")
require(not switch_req(viewer,vc,"status")["source_allowed"],"viewer cannot change source visibility")
source_command("hide_source",source,403,viewer,vc)
source_command("hide_source",{**source,"id":777},409)
source_command("show_source",source,409)
switch_req(owner,sc,"stop_stream",409)
switch_req(owner,sc,"start_record",409)
queued=source_command("hide_source",source)
hidden={**source,"enabled":False}
require(extended_beat(items=[hidden,preview_source])["obs_command"] is None,"local source change cancels stale queued visibility command")
require(switch_req(owner,sc,"status",watch=queued["id"])["last"]["outcome"]=="canceled","stale source cancellation visible")
queued=source_command("show_source",hidden)
cmd=extended_beat(items=[hidden,preview_source])["obs_command"]
require(cmd["id"]==queued["id"] and cmd["source_item"]==hidden and cmd["switch_context"]==ctx and cmd["action"]=="show_source","scene/item/state scoped visibility command")
require(extended_beat(items=[hidden,preview_source])["obs_command"] is None,"visibility command delivered once")
extended_beat(result={"id":cmd["id"],"outcome":"success","result_code":"verified"})
require(switch_req(owner,sc,"status",watch=cmd["id"])["last"]["outcome"]=="success","visibility verified result")
extended_beat(output=True,record_enabled=False)
switch_req(owner,sc,"start_record",409)
extended_beat(output=True)
status=switch_req(owner,sc,"status")
require(status["outputs"]["start_record"] and status["outputs"]["stop_stream"] and not status["recording"],"streaming and recording status independent")
switch_req(viewer,vc,"start_record",403)
switch_req(owner,sc,"start_record",409,target="arbitrary")
queued=switch_req(owner,sc,"start_record")
require(extended_beat(output=False)["obs_command"] is None,"scheduler output reservation at dispatch blocks start record")
extended_beat(output=True)
queued=switch_req(owner,sc,"start_record")
cmd=extended_beat(output=True)["obs_command"]
require(cmd["id"]==queued["id"] and cmd["action"]=="start_record" and "target" not in cmd and cmd["switch_expires_at"]>int(time.time()),"typed short-lived record command")
extended_beat(output=True,recording=True,result={"id":cmd["id"],"outcome":"success","result_code":"verified"})
status=switch_req(owner,sc,"status",watch=cmd["id"])
require(status["recording"] and status["outputs"]["stop_record"] and not status["outputs"]["start_record"],"record start state verified")
queued=switch_req(owner,sc,"stop_record")
cmd=extended_beat(output=True,recording=True)["obs_command"]
require(cmd["id"]==queued["id"] and cmd["action"]=="stop_record","stop record delivered")
extended_beat(output=True,result={"id":cmd["id"],"outcome":"success","result_code":"verified"})
queued=switch_req(owner,sc,"stop_stream")
cmd=extended_beat(output=True)["obs_command"]
require(cmd["id"]==queued["id"] and cmd["action"]=="stop_stream","stop stream delivered")
extended_beat(output=True,state="ready",result={"id":cmd["id"],"outcome":"success","result_code":"verified"})
require(switch_req(owner,sc,"status")["outputs"]["start_stream"],"start stream available once stopped")
queued=switch_req(owner,sc,"start_stream")
cmd=extended_beat(output=True,state="ready")["obs_command"]
require(cmd["id"]==queued["id"] and cmd["action"]=="start_stream","start stream delivered")
extended_beat(output=True,result={"id":cmd["id"],"outcome":"success","result_code":"verified"})
print("PASS: scoped source visibility, local consent, reservation protection, recording and streaming commands")

# 0.9.0: guarded mixer control, role and consent, stale local modifications.
mic={"name":"Mic <test>","uuid":"11111111-2222-3333-4444-555555555555","db":-12.5,"muted":False,"peak_db":-20.1}
def audio_beat(input_state=mic, enabled=True, result=None):
    payload={"agent_id":obs_info["agent_id"],"hostname":"OBS-TEST","agent_version":"0.9.0",
             "obs":{"state":"streaming","recording":False,"safe_to_close":False,"remote_enabled":True},
             "obs_details":{**live,"audio_enabled":enabled,"audio":[input_state]}}
    if result:payload["obs_result"]=result
    return json.loads(obs_agent.req("/api.php?action=heartbeat",200,body=payload,token=obs_info["token"]))
def audio_command(action,input_state=mic,value=None,expected=200,client=owner,csrf=sc):
    payload={k:input_state[k] for k in ("name","uuid","db","muted")}
    return switch_req(client,csrf,action,expected,target=input_state["name"],context=json.dumps(ctx),audio_command=json.dumps({**payload,"value_db":value}))
switch_req(owner,sc,"status")
require(audio_beat()["audio_active"],"selected regia activates audio lease")
require(switch_req(owner,sc,"status")["audio_allowed"],"operator mixer available")
require(not switch_req(viewer,vc,"status")["audio_allowed"],"viewer mixer read-only")
audio_command("mute_input",expected=403,client=viewer,csrf=vc)
audio_command("set_input_volume",value=27,expected=409)
audio_command("unmute_input",expected=409)
audio_beat(enabled=False)
audio_command("mute_input",expected=409)
audio_beat()
queued=audio_command("set_input_volume",value=-6)
require(audio_beat({**mic,"db":-8})["obs_command"] is None,"local fader changes cancel queued command")
require(switch_req(owner,sc,"status",watch=queued["id"])["last"]["outcome"]=="canceled","stale audio cancellation visible")
audio_beat()
queued=audio_command("mute_input")
cmd=audio_beat()["obs_command"]
require(cmd["id"]==queued["id"] and cmd["audio_command"]["name"]==mic["name"] and cmd["audio_command"]["uuid"]==mic["uuid"] and cmd["audio_command"]["value_db"] is None,"scoped explicit mute")
require(audio_beat()["obs_command"] is None,"mute delivered once")
audio_beat({**mic,"muted":True},result={"id":cmd["id"],"outcome":"success","result_code":"verified"})
require(switch_req(owner,sc,"status",watch=cmd["id"])["last"]["outcome"]=="success","audio result verified")
extended_beat(output=True)
print("PASS: audio lease, role, consent, stale fader, identity and confirmed mute")

# 0.3.0: persisted schedule, recurrence, conflict, scope, revision and outbox.
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
rome=ZoneInfo("Europe/Rome")
local_start=datetime.now(rome).replace(hour=18,minute=0,second=0,microsecond=0)+timedelta(days=1)
schedule_url="/palinsesto.php?regia="+obs_info["agent_id"]+"&from="+local_start.strftime("%Y-%m-%d")
params={"agent":obs_info["agent_id"],"title":"Messa <test>","profile":"Offline <profile>","collection":"Messa",
        "start":local_start.strftime("%Y-%m-%dT%H:%M"),"duration":"60","prep":"10","lead":"1","tail":"1","close":"2",
        "close_obs":"1","repeat":"daily","until":(local_start+timedelta(days=2)).strftime("%Y-%m-%d")}
# The live catalog intentionally superseded the old cached profile. It must
# not silently permit the stale profile in a new scheduled event.
stale=submit(owner,schedule_url,"create",expected=200,**params)
require("Seleziona un profilo e una raccolta dal catalogo memorizzato della regia." in stale,
        "scheduler refuses the superseded profile after live catalog refresh")
# Live switcher tests above legitimately replaced the persistent OBS catalog with
# the most recent online profiles. Restore an explicit offline planning fixture
# (both kinds) before testing the scheduler; never rely on earlier cached data.
observed=time.strftime("%Y-%m-%dT%H:%M:%SZ",time.gmtime())
planning_heartbeat={**heartbeat,"obs":{**heartbeat["obs"],"state":"closed","safe_to_close":False},
    "obs_catalog":{"profiles":{"names":["Offline <profile>"],"observed_utc":observed},
                   "collections":{"names":["Messa"],"observed_utc":observed}}}
obs_agent.req("/api.php?action=heartbeat",200,body=planning_heartbeat,token=obs_info["token"])
viewer.req(schedule_url,200)
planning_html=owner.req(schedule_url,200)
require('value="Offline &lt;profile&gt;"' in planning_html and 'value="Messa"' in planning_html,
        "offline planning fixture has the current profile and collection")
submit(viewer,schedule_url,"create",expected=403,**params)
submit(owner,schedule_url,"create",**params)
html=owner.req(schedule_url,200)
require("Messa &lt;test&gt;" in html and "Programmato" in html,"scheduler UI escapes title and shows events")
html=submit(owner,schedule_url,"create",expected=200,**params)
require("Sovrapposizione" in html,"technical reservation conflict rejected")
sync={"agent_id":obs_info["agent_id"],"revision":-1,"day":0,"enabled":False,"results":[]}
obs_agent.req("/schedule_api.php",401,body=sync)
other_agent.req("/schedule_api.php",401,body=sync,token=other_info["token"])
snap=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
require(len(snap["events"])==3 and snap["lease_until"]-snap["server_at"]==86400,"recurrences and offline lease")
event=snap["events"][0]
require(event["stream_at"]==event["start_at"]-60 and event["stop_at"]==event["end_at"]+60 and event["profile"]=="Offline <profile>","resolved event phases and cached OBS catalog")
sync.update(revision=snap["revision"],day=snap["day"],enabled=True)
ack=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
require(ack["events"] is None,"unchanged revision does not resend snapshot")
require("Palinsesto confermato" in owner.req(schedule_url,200),"acknowledged schedule shown")
out={"event_id":event["id"],"revision":event["revision"],"phase":"prepare","outcome":"skipped","code":"manual","at":int(time.time())}
foreign={**sync,"agent_id":other_info["agent_id"],"revision":-1,"day":0,"results":[out]}
require(json.loads(other_agent.req("/schedule_api.php",200,body=foreign,token=other_info["token"]))["accepted"]==[],"result scoped to assigned agent")
sync["results"]=[out]
first=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
second=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
require(first["accepted"]==second["accepted"]==[event["id"]+":1:prepare"],"idempotent durable action result")
submit(owner,schedule_url,"cancel",agent=obs_info["agent_id"],id=event["id"],revision=event["revision"])
sync["results"]=[]
new=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
require(new["revision"]>snap["revision"] and next(x for x in new["events"] if x["id"]==event["id"])["canceled"],"explicit cancellation and revision")
require("Esiti della revisione precedente" in owner.req(schedule_url,200),"old offline outcome remains visible")
print("PASS: scheduler integration")
# 0.7.0: authenticated, expiring override request and persistent receipt.
override_start=(datetime.now(rome)+timedelta(minutes=45)).replace(second=0,microsecond=0)
override_url="/palinsesto.php?regia="+obs_info["agent_id"]+"&from="+override_start.strftime("%Y-%m-%d")
submit(owner,override_url,"create",**{**params,"title":"Override fixture","start":override_start.strftime("%Y-%m-%dT%H:%M"),"repeat":"none","until":""})
status={"token":"0"*32,"remote":True,"current":None,"receipt":None}
sync.update(revision=-1,day=0,results=[],override_status=status)
ovsnap=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
oe=next(x for x in ovsnap["events"] if x["title"]=="Override fixture")
sync.update(revision=ovsnap["revision"],day=ovsnap["day"])
obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"])
ovpage="/override.php?event="+oe["id"]
submit(viewer,ovpage,"hold",expected=403,token=status["token"],revision=oe["revision"])
denied=submit(owner,ovpage,"hold",expected=200,token="1"*32,revision=oe["revision"])
require("stato cambiato" in denied,"stale override generation denied")
submit(owner,ovpage,"hold",token=status["token"],revision=oe["revision"])
cmd=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))["override_command"]
require(cmd["event_id"]==oe["id"] and cmd["action"]=="hold" and cmd["expires_at"]>int(time.time()),"assigned override delivered")
again=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))["override_command"]
require(again["id"]==cmd["id"],"same durable request id until receipt")
foreign_status={**status,"current":{"event_id":oe["id"],"revision":oe["revision"],"mode":"hold","at":int(time.time()),"until":0}}
obs_agent.req("/schedule_api.php",400,body={**sync,"override_status":{**status,"current":{**foreign_status["current"],"mode":"invalid"}}},token=obs_info["token"])
other_agent.req("/schedule_api.php",400,body={**sync,"agent_id":other_info["agent_id"],"override_status":foreign_status},token=other_info["token"])
sync["override_status"]={**foreign_status,"token":"a"*32,"receipt":{"id":cmd["id"],"outcome":"accepted","code":"accepted"}}
require(json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))["override_command"] is None,"receipt clears pending override")
require("OVERRIDE ATTIVO" in owner.req(ovpage,200),"override state shown on web")
require("OVERRIDE" in owner.req("/index.php",200),"override badge shown on dashboard")
# Simulate a local release with a new generation (no repeat of old command).
sync["override_status"]={"token":"b"*32,"remote":True,"current":None,"receipt":sync["override_status"]["receipt"]}
require(json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))["override_command"] is None,"released override not replayed")
sync.pop("override_status")
print("PASS: scoped override queue, stale token, viewer authorization, receipt and publication")

# Page permissions, moved setup actions, callback state and worker auth without real Google calls.
yt_html=owner.req("/youtube.php",200)
require("YouTube Live Manager" in yt_html and 'name="client_secret"' not in yt_html,"operational YouTube page without OAuth settings")
owner.req("/pairings.php",303)
setup_url="/system_setup.php?tab=youtube"
setup_html=owner.req(setup_url,200)
require("Client secret" in setup_html and "https://127.0.0.1:8089/youtube_callback.php" in setup_html,"OAuth setup and unchanged callback URI")
guide=owner.req("/system_setup.php?tab=guida",200)
require("YouTube Data API v3" in guide and "youtube.force-ssl" in guide and "https://127.0.0.1:8089/youtube_callback.php" in guide,"Google Cloud guide with installation-specific URI")
owner.req(setup_url,403,form={"csrf":"bad","action":"settings"})
submit(owner,setup_url,"settings",client_id="fixture.apps.googleusercontent.com",client_secret="fixture-secret")
setup_html=owner.req(setup_url,200)
require("Credenziali OAuth salvate e cifrate" in setup_html and "Collega / riautorizza un canale" in setup_html and "fixture-secret" not in setup_html,"OAuth save, connection action and secret not rendered")
submit(owner,setup_url,"connect") # only checks server's OAuth redirect; never follows it
require("Sincronizzazione automatica" in owner.req("/system_setup.php?tab=cron",200),"cron configuration moved to setup")
require("Client secret" not in viewer.req("/youtube.php",200),"viewer cannot see OAuth settings")
submit(viewer,"/youtube.php","settings",expected=403,client_id="fixture.apps.googleusercontent.com",client_secret="fixture-secret")
owner.req("/youtube_worker.php",405)
owner.req("/youtube_worker.php",401,form={})
owner.req("/youtube_callback.php",403,form={"state":"a"*64,"code":"fake"})
print("PASS: YouTube authorization boundaries")

# Full gate test with a fixture representing a connected Google channel, no external calls.
import subprocess
def yt_fixture(action, identifier, *args):
    return subprocess.check_output(["php","tests/youtube_fixture.php",action,identifier,*args],
        env={**os.environ,"SC_TEST_MODE":"1"},text=True).strip()
template_id=yt_fixture("template",obs_info["agent_id"])
require("Canale test" in owner.req(setup_url,200) and "Canale test" in owner.req("/youtube.php",200),"existing channel visible in setup and operational page")
yt_params={**params,"title":"YT gate fixture","start":(local_start+timedelta(hours=3)).strftime("%Y-%m-%dT%H:%M"),
           "repeat":"none","youtube_template":template_id}
submit(owner,schedule_url,"create",**yt_params)
sync.update(revision=-1,day=0,results=[])
gate=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
pending=next(x for x in gate["pending_events"] if x["title"]=="YT gate fixture")
require(all(x["id"]!=pending["id"] for x in gate["events"]),"unprepared YouTube event display-only")
require("YT gate fixture" in owner.req(schedule_url,200),"YouTube event present centrally")
require("mock-credential" not in json.dumps(gate),"OAuth secret not sent to agent")
yt_fixture("ready",pending["id"])
sync.update(revision=gate["revision"],day=gate["day"])
authorized=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
require(authorized["revision"]>gate["revision"] and any(x["id"]==pending["id"] for x in authorized["events"]) and
        all(x["id"]!=pending["id"] for x in authorized["pending_events"]),"prepared broadcast enters executable plan")
# The alert is deliberately not a scheduler authorization gate.
chat_id=pending["id"]
def chat_panel():
    html=owner.req("/youtube.php",200)
    return html.split('id="chat-'+chat_id+'"',1)[1].split('</article>',1)[0]
require("Chat richiesta: No" in chat_panel() and "Da disattivare in Studio" in chat_panel(),
        "default chat warning stays visible even when broadcast is ready")
html=submit(owner,"/youtube.php","chat_template",expected=200,id=template_id,expected_chat="unset",chat="1")
require("Preferenza chat salvata per i nuovi eventi." in html and "Chat richiesta: No" in chat_panel(),
        "editing model does not affect planned occurrence")
submit(owner,"/youtube.php","chat_template",expected=200,id=template_id,expected_chat="1",chat="0")
video=yt_fixture("broadcast",chat_id)
csrf,_=owner.csrf("/youtube.php")
chat_form={"csrf":csrf,"id":chat_id,"return":"youtube","expected_chat":"0","video":video}
viewer_csrf,_=viewer.csrf()
viewer.req("/youtube_chat.php",403,form={**chat_form,"csrf":viewer_csrf,"action":"confirm"})
owner.req("/youtube_chat.php",403,form={**chat_form,"csrf":"bad","action":"confirm"})
owner.req("/youtube_chat.php",303,form={**chat_form,"video":"wrong","action":"confirm"})
require("Da disattivare in Studio" in chat_panel(),"stale video cannot confirm chat")
owner.req("/youtube_chat.php",303,form={**chat_form,"action":"confirm"})
require("Confermata dall’operatore" in chat_panel() and "Da disattivare in Studio" not in chat_panel(),
        "manual confirmation clears warning only")
owner.req("/youtube_chat.php",303,form={**chat_form,"action":"clear"})
require("Da disattivare in Studio" in chat_panel(),"warning can be reopened")
owner.req("/youtube_chat.php",303,form={**chat_form,"action":"preference","chat":"1"})
require("Chat richiesta: Sì" in chat_panel() and "Da disattivare in Studio" not in chat_panel(),
        "per-occurrence chat preference editable")
owner.req("/youtube_chat.php",303,form={**chat_form,"expected_chat":"1","action":"preference","chat":"0"})
require("Da disattivare in Studio" in chat_panel(),"restoring no-chat restores warning")
sync.update(revision=authorized["revision"],day=authorized["day"],results=[])
chat_sync=json.loads(obs_agent.req("/schedule_api.php",200,body=sync,token=obs_info["token"]))
require(chat_sync["revision"]==authorized["revision"] and chat_sync["events"] is None,
        "chat-only changes never revoke or republish executable plan")
submit(owner,schedule_url,"cancel",agent=obs_info["agent_id"],id=pending["id"],revision=pending["revision"])
print("PASS: YouTube gate and cancellation")

# A one-shot at 90 days remains accessible in central UI and has its own create-link action.
far_start=local_start+timedelta(days=90)
far_url="/palinsesto.php?regia="+obs_info["agent_id"]+"&from="+far_start.strftime("%Y-%m-%d")
submit(owner,far_url,"create",**{**yt_params,"title":"YT one shot far","start":far_start.strftime("%Y-%m-%dT%H:%M")})
far_html=owner.req(far_url,200)
require("YT one shot far" in far_html and "Crea / aggiorna link ora" in far_html,"far-future one-shot visible and individually publishable")
require("Crea / aggiorna link ora" not in viewer.req(far_url,200),"viewer cannot invoke one-shot creation")
print("PASS: far-future one-shot UI")


# Catalog selectors are paired, even if a stale form is submitted directly.
yt_fixture("catalogs",obs_info["agent_id"],"one")
yt_fixture("catalogs",other_info["agent_id"],"two")
csrf,html=owner.csrf("/youtube.php")
require('name="stream" required disabled' in html and 'name="profile" required disabled' in html and
        'name="playlist" disabled' in html and 'youtube_catalogs.js' in html,"model form starts blocked")
pair_one={"channel":"UC_catalog_one","agent":obs_info["agent_id"]}
pair_two={"channel":"UC_catalog_two","agent":other_info["agent_id"]}
endpoint="/youtube_catalogs.php"
Client().req(endpoint,401,form=pair_one)
owner.req(endpoint,405)
owner.req(endpoint,403,form={**pair_one,"csrf":"bad"})
viewer_csrf,_=viewer.csrf()
viewer.req(endpoint,403,form={**pair_one,"csrf":viewer_csrf})
def catalogs(pair):
    return json.loads(owner.req(endpoint,200,form={**pair,"csrf":csrf}))
one=catalogs(pair_one)
two=catalogs(pair_two)
mixed=catalogs({**pair_one,"agent":pair_two["agent"]})
require(one["streams"]==[{"id":"key_one","title":"Key one"}] and one["profiles"]==["Profile one"] and
        two["streams"]==[{"id":"key_two","title":"Key two"}] and two["profiles"]==["Profile two"] and
        mixed["playlists"]==[{"id":"playlist_one","title":"Playlist one"}] and mixed["profiles"]==["Profile two"] and
        len({one["token"],two["token"],mixed["token"]})==3 and "refresh_secret" not in json.dumps(one),
        "catalog requests isolated by channel and regia")
values={**pair_two,"csrf":csrf,"action":"template","label":"Catalog regression fixture","default_title":"Live test",
        "stream":"key_two","profile":"Profile two","playlist":"playlist_two","privacy":"private","kids":"0","confirm_mapping":"1"}
html=owner.req("/youtube.php",200,form={**values,"catalog_token":one["token"]})
require("Cataloghi cambiati" in html and "Modello creato." not in html,"stale catalog token rejected even with otherwise valid pair")
html=owner.req("/youtube.php",200,form={**values,"catalog_token":two["token"],"stream":"key_one"})
require("Chiave o profilo OBS non presenti" in html,"cross-channel key rejected")
html=owner.req("/youtube.php",200,form={**values,"catalog_token":two["token"],"profile":"Profile one"})
require("Chiave o profilo OBS non presenti" in html,"cross-regia OBS profile rejected")
html=owner.req("/youtube.php",200,form={**values,"catalog_token":two["token"],"playlist":"playlist_one"})
require("Playlist non valida" in html,"cross-channel playlist rejected")
html=owner.req("/youtube.php",200,form={**values,"catalog_token":two["token"],"chat":"invalid"})
require("Preferenza chat non valida" in html,"invalid chat preference rejected")
html=owner.req("/youtube.php",200,form={**values,"catalog_token":two["token"],"chat":"1","kids":"1"})
require("destinati ai bambini" in html,"chat on rejected for made-for-kids content")
html=owner.req("/youtube.php",200,form={**values,"catalog_token":two["token"]})
require("Modello creato." in html,"current catalog token and matching options permit creation")
print("PASS: YouTube model catalog authorization and stale selection regression")

# Per-installation branding: validate the actual repository, including any
# owner-provided assets. Only create temporary fixtures in a clean checkout.
assets=Path("webapp/public/assets")
all_theme_files=[assets/"images"/name for name in (
    "login-bg.webp","login-bg-mobile.webp","dashboard-bg.webp","dashboard-bg-mobile.webp","logo.png")]
all_theme_files.append(assets/"custom.css")
fixture_files=[assets/"images/login-bg.webp",assets/"images/dashboard-bg-mobile.webp",assets/"images/logo.png",assets/"custom.css"]
guest=Client()
def expected_theme(prefix,page_class):
    classes=[page_class]
    if (assets/"images"/f"{prefix}-bg.webp").is_file():classes.append("has-theme-bg")
    if (assets/"images"/f"{prefix}-bg-mobile.webp").is_file():classes.append("has-theme-bg-portrait")
    if (assets/"images/logo.png").is_file():classes.append("has-brand-logo")
    return 'class="'+" ".join(classes)+'"'
def check_theme_pages(label):
    guest_html=guest.req("/index.php",200)
    owner_html=owner.req("/index.php",200)
    css_exists=(assets/"custom.css").is_file()
    require(expected_theme("login","page-public") in guest_html and expected_theme("dashboard","page-app") in owner_html and
            'assets/theme.css' in guest_html and 'assets/theme.css' in owner_html and
            (('assets/custom.css?' in guest_html and 'assets/custom.css?' in owner_html and
              owner_html.index('assets/theme.css')<owner_html.index('assets/custom.css?')) if css_exists else
             ('assets/custom.css?' not in guest_html and 'assets/custom.css?' not in owner_html)),
            label)
check_theme_pages("theme matches optional files in repository")
if not any(path.exists() or path.is_symlink() for path in all_theme_files):
    created=[]
    try:
        for path in fixture_files:
            path.touch(exist_ok=False)
            created.append(path)
        check_theme_pages("optional images isolated by page type, custom CSS loaded last")
    finally:
        for path in created:path.unlink(missing_ok=True)
else:
    print("PASS: existing personal theme assets left untouched (isolated combinations covered by theme_test.php)")

# 0.8.0: alerts authorized administration, secret redaction, filtering and safe initial configuration.
alerts_url="/alerts.php"
alerts_setup="/alerts_setup.php"
Client().req(alerts_url,303)
Client().req("/alerts_worker.php",405)
Client().req("/alerts_worker.php",401,form={})
viewer.req(alerts_url,200)
viewer.req(alerts_setup,403)
viewer_csrf,_=viewer.csrf()
viewer.req(alerts_url,403,form={"csrf":viewer_csrf,"action":"scan"})
owner.req(alerts_url,403,form={"csrf":"bad","action":"scan"})
csrf,setup_html=owner.csrf(alerts_setup)
require("Telegram" in setup_html and "E-mail" in setup_html and "Regole di monitoraggio" in setup_html,"notification setup available to administrator")
fake_token="123456789:"+("X"*30)
owner.req(alerts_setup,303,form={"csrf":csrf,"action":"settings","cron_minutes":"60","telegram_token":fake_token,
                               "telegram_chat":"-100123456789","email_from":"sc@example.invalid","email_to":"notify@example.invalid"})
setup_html=owner.req(alerts_setup,200)
require(fake_token not in setup_html and "Token salvato" in setup_html,"Telegram bot token never echoed")
owner.req(alerts_setup,403,form={"csrf":"bad","action":"settings"})
# Disable notifications globally; only monitor offline and use an explicit rule for the known agent.
owner.req(alerts_setup,303,form={"csrf":csrf,"action":"rules","scope":obs_info["agent_id"],"monitor[]":"agent_offline"})
require("Regole personalizzate" in owner.req(alerts_setup+"?regia="+obs_info["agent_id"],200),"per-regia alert rules saved")
submit(owner,alerts_url,"scan")
page=owner.req(alerts_url,200)
require("Centro allarmi" in page and "Controllo completato" in page,"manual scan succeeds without outbound notifications")
require("Centro allarmi" in owner.req("/index.php",200),"dashboard links to alert center")
cron_page=submit(owner,"/system_setup.php?tab=cron","cron_key",expected=200)
cron_key=re.search(r'<pre class="secret">([a-f0-9]{64})</pre>',cron_page)[1]
Client().req("/alerts_worker.php",401,form={},cron="f"*64)
# A valid watchdog request performs a scan, without contacting Google or claiming to be the primary cron.
watchdog=json.loads(Client().req("/alerts_worker.php",200,form={},cron=cron_key))
require("alerts" in watchdog and watchdog["cron_late"] is False and "Nessun passaggio automatico" in owner.req(alerts_url,200),
        "authenticated independent watchdog never updates main cron timestamp")
owner.req(alerts_setup,303,form={"csrf":csrf,"action":"reset_rules","scope":obs_info["agent_id"]})
require("usa i predefiniti" in owner.req(alerts_setup+"?regia="+obs_info["agent_id"],200),"per-regia rules reset")
print("PASS: alerts permissions, redacted credential, per-regia inheritance and manual scan")

# 0.10.0: signed update catalog, separate per-agent authorization and receipt.
import subprocess
import tempfile
updates_url="/updates.php"
Client().req(updates_url,303)
viewer.req(updates_url,403)
owner.req(updates_url,403,form={"csrf":"wrong","action":"settings"})
with tempfile.TemporaryDirectory() as td:
    keypath=Path(td)/"test.key"
    subprocess.run(["openssl","genpkey","-algorithm","RSA","-pkeyopt","rsa_keygen_bits:3072","-out",str(keypath)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    pem=subprocess.check_output(["openssl","pkey","-in",str(keypath),"-pubout"]).decode()
    der=subprocess.check_output(["openssl","pkey","-in",str(keypath),"-pubout","-outform","DER"])
    fingerprint=hashlib.sha256(der).hexdigest()
    def signed_release(v):
        payload=json.dumps({"schema":1,"repository":"iz2zoz/StreamControl","version":v,
            "url":f"https://github.com/iz2zoz/StreamControl/releases/download/v{v}/StreamControl-Agent-{v}-win-x64-setup.exe",
            "sha256":"a"*64,"size":100000},separators=(",",":")).encode()
        sig=subprocess.check_output(["openssl","dgst","-sha256","-sign",str(keypath)],input=payload)
        return {"payload":base64.b64encode(payload).decode(),"signature":base64.b64encode(sig).decode()}
    submit(owner,updates_url,"settings",public_key=pem)
    env=signed_release("0.10.1")
    bad=submit(owner,updates_url,"import",expected=200,manifest=json.dumps({**env,"payload":"e30="}))
    require("Firma release non valida" in bad,"invalid release signature rejected")
    submit(owner,updates_url,"import",manifest=json.dumps(env))
    old=submit(owner,updates_url,"import",expected=200,manifest=json.dumps(signed_release("0.10.0")))
    require("Release precedente rifiutata" in old,"catalog rollback rejected")
    require("0.10.1" in owner.req(updates_url,200),"verified catalog displayed")
    update_agent,update_info=create_regia("UPDATE-TEST")
    endpoint="/update_api.php"
    report={"agent_id":update_info["agent_id"],"version":"0.10.0","mode":"manual","fingerprint":fingerprint,"ready":True,"reason":"ready"}
    Client().req(endpoint,401,body=report)
    other_agent.req(endpoint,401,body=report,token=other_info["token"])
    def check_update(**values):
        return json.loads(update_agent.req(endpoint,200,body={**report,**values},token=update_info["token"]))
    require(check_update()["envelope"]==env,"agent receives signed manifest unchanged")
    submit(owner,updates_url,"queue",agent=update_info["agent_id"])
    queue_html=owner.req(updates_url,200)
    job=re.search(r'name="job" value="([a-f0-9]{32})"',queue_html)[1]
    require("Stato OBS non ricevuto" in queue_html,"dashboard explains missing central OBS status")
    preflight=check_update()
    require(preflight["job_id"] is None and preflight["server_reason"]=="obs_missing","download offer blocked without recent OBS and scheduler")
    require(check_update(claim=job)["approved"] is False,"claim without readiness blocked")
    obs_beat(update_agent,update_info,state="ready",recording=False,safe=True)
    require(check_update()["server_reason"]=="obs_open" and check_update()["job_id"] is None,"OBS open withholds offer")
    obs_beat(update_agent,update_info,state="closed",recording=False,safe=False)
    require(check_update()["server_reason"] in ("schedule_missing","schedule_revision"),"closed OBS alone is insufficient")
    su={"agent_id":update_info["agent_id"],"revision":-1,"day":0,"enabled":False,"results":[]}
    sr=json.loads(update_agent.req("/schedule_api.php",200,body=su,token=update_info["token"]))
    su.update(revision=sr["revision"],day=sr["day"])
    update_agent.req("/schedule_api.php",200,body=su,token=update_info["token"])
    offer=check_update()
    require(offer["job_id"]==job and offer["server_reason"]=="ready","fresh OBS and acknowledged schedule authorize download offer")
    obs_beat(update_agent,update_info,state="ready",recording=False,safe=True)
    require(check_update(claim=job)["approved"] is False,"claim rechecks central conditions after offer")
    obs_beat(update_agent,update_info,state="closed",recording=False,safe=False)
    require(check_update(claim=job)["approved"] is True,"fresh closed OBS and acknowledged schedule authorize claim")
    require(check_update(claim=job)["approved"] is False,"claim cannot be repeated")
    receipt={"id":job,"agent_id":update_info["agent_id"],"outcome":"success","code":"verified"}
    require(check_update(version="0.10.1",receipt=receipt)["receipt_ack"]==job,"verified receipt acknowledged")
    require("Verificato" in owner.req(updates_url,200),"successful update in history")
print("PASS: signed update catalog and safe claim/receipt flow")

# 0.11.0 reports: backwards-compatible heartbeat, authenticated filters/export and permissions.
import csv, io
Client().req("/reports.php",303)
report_agent,report_info=create_regia("=REPORT-FIXTURE")
report_url="/reports.php?view=sessions&regia="+report_info["agent_id"]
report_details={**details,"stream_seconds":30,"stream_kbps":4321,"stream_skipped":5,"stream_frames":2000}
require(details_beat(report_agent,report_info,details=report_details,state="streaming",safe=False)["agent_id"]==report_info["agent_id"],"report collector does not alter heartbeat protocol")
page=owner.req(report_url,200)
require("=REPORT-FIXTURE" in page and "4321" in page and "In osservazione" in page,"active session and observed bitrate shown")
require("=REPORT-FIXTURE" in viewer.req(report_url,200),"viewer may read history")
require("Conservazione telemetria" not in viewer.req(report_url,200),"viewer cannot manage retention")
submit(viewer,"/reports.php","retention",days="30",expected=403)
owner.req("/reports.php",403,form={"action":"retention","csrf":"bad","days":"30"})
csv_text=owner.req(report_url+"&export=csv",200)
csv_rows=list(csv.reader(io.StringIO(csv_text.lstrip("\ufeff")),delimiter=";"))
require(len(csv_rows)==2 and csv_rows[1][0]=="'=REPORT-FIXTURE","CSV escaped formula and scoped to selected regia")
require("4321,0" in csv_rows[1],"CSV numeric bitrate")
require("Sessioni OBS" in owner.req("/reports.php?view=actions",200),"actions report loads")
require("Eventi programmati" in owner.req("/reports.php?view=events",200),"scheduler report loads")
submit(owner,"/reports.php","retention",days="90")
require("Conservazione salvata" in owner.req("/reports.php",200),"admin retention policy saved")
submit(owner,"/reports.php","retention",days="180")
print("PASS: reports, CSV, retention authorization, observational data")

# 0.12.0: encrypted export, administrator reauth, non-destructive uploaded verification.
Client().req("/backup.php",303)
viewer.req("/backup.php",403)
backup_csrf,_=owner.csrf("/backup.php")
fixture_pass="ci-backup-passphrase-only"
backup_form={"action":"export","csrf":backup_csrf,"passphrase":fixture_pass,"confirm_passphrase":fixture_pass,
             "current_password":PASSWORD,"current_otp":codes[9]}
owner.req("/backup.php",403,form=dict(backup_form,csrf="invalid"))
require("Password o nuovo codice MFA non validi" in owner.req("/backup.php",200,form=dict(backup_form,current_password="invalid")),"backup rejects invalid password")
archive=owner.req("/backup.php",200,form=backup_form,binary=True)
require(archive.startswith(b"SCBK1\n") and EMAIL.encode() not in archive and len(archive)>50,"encrypted backup download")
require("Password o nuovo codice MFA non validi" in owner.req("/backup.php",200,form=backup_form),"backup requires unused MFA")
def verify_archive(blob,passphrase):
    boundary="SC-test-backup-boundary-"+os.urandom(8).hex()
    parts=[]
    for name,value in {"csrf":backup_csrf,"action":"verify","passphrase":passphrase}.items():
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
    parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="backup_file"; filename="test.scbackup"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()+blob+b"\r\n")
    parts.append(f"--{boundary}--\r\n".encode())
    return owner.req("/backup.php",200,multipart=(b"".join(parts),"multipart/form-data; boundary="+boundary))
require("Nessun dato importato" in verify_archive(archive,fixture_pass),"authenticated archive verification")
require("Backup non decifrabile" in verify_archive(archive,"wrong-fixture-passphrase"),"incorrect backup passphrase rejected")
require("Backup non decifrabile" in verify_archive(archive[:-1]+bytes([archive[-1]^1]),fixture_pass),"tampered file rejected")
require("=REPORT-FIXTURE" in owner.req(report_url,200),"verification preserves running installation")

# 0.12.1: early override on a new, synchronized regia two days before nominal start.
far_agent,far_info=create_regia("OVERRIDE-FUTURE")
far_agent.req("/api.php?action=heartbeat",200,body={**planning_heartbeat,"agent_id":far_info["agent_id"],"hostname":"OVERRIDE-FUTURE","agent_version":"0.12.1"},token=far_info["token"])
far_start=(datetime.now(rome)+timedelta(days=2)).replace(second=0,microsecond=0)
far_url="/palinsesto.php?regia="+far_info["agent_id"]+"&from="+far_start.strftime("%Y-%m-%d")
submit(owner,far_url,"create",**{**params,"agent":far_info["agent_id"],"title":"Early override fixture","start":far_start.strftime("%Y-%m-%dT%H:%M"),"repeat":"none","until":""})
far_status={"token":"c"*32,"remote":True,"current":None,"receipt":None}
far_sync={"agent_id":far_info["agent_id"],"revision":-1,"day":0,"enabled":True,"results":[],"override_status":far_status}
far_snap=json.loads(far_agent.req("/schedule_api.php",200,body=far_sync,token=far_info["token"]))
far_event=next(x for x in far_snap["events"] if x["title"]=="Early override fixture")
far_page="/override.php?event="+far_event["id"]
require("Palinsesto non ancora confermato" in owner.req(far_page,200),"override explains unacknowledged revision")
far_sync.update(revision=far_snap["revision"],day=far_snap["day"])
far_agent.req("/schedule_api.php",200,body=far_sync,token=far_info["token"])
require("Avvio anticipato" in owner.req(far_page,200),"distant event available after sync")
submit(viewer,far_page,"start_now",expected=403,revision=far_event["revision"],token=far_status["token"])
submit(owner,far_page,"start_now",revision=far_event["revision"],token=far_status["token"])
far_cmd=json.loads(far_agent.req("/schedule_api.php",200,body=far_sync,token=far_info["token"]))["override_command"]
require(far_cmd["event_id"]==far_event["id"] and far_cmd["action"]=="start_now","distant override reaches assigned agent")
# Simulate a verified start as the agent would report; new snapshot is marked
# consumed for safety, while an existing owning agent freezes its local stop.
observed=int(time.time())
far_sync["results"]=[{"event_id":far_event["id"],"revision":far_event["revision"],"phase":"start","outcome":"ok","code":"verified","at":observed}]
far_sync["override_status"]={"token":"d"*32,"remote":True,"current":{"event_id":far_event["id"],"revision":far_event["revision"],"mode":"start","at":observed,"until":observed+3600,"shifted":True},"receipt":{"id":far_cmd["id"],"outcome":"accepted","code":"accepted"}}
consumed=json.loads(far_agent.req("/schedule_api.php",200,body=far_sync,token=far_info["token"]))
spent=next(x for x in consumed["events"] if x["id"]==far_event["id"])
require(spent["consumed"] and spent["canceled"] and consumed["revision"]>far_snap["revision"],"central snapshot prevents new cache repeating an early start")
require("tentativo di avvio registrato" in submit(owner,far_url,"cancel",expected=200,agent=far_info["agent_id"],id=far_event["id"],revision=far_event["revision"]),"early executed occurrence cannot be edited or canceled for reuse")
# Audit maintenance authorization and fresh MFA.
audit_page="/index.php?view=audit"
viewer.req(audit_page,403)
bad_csrf,_=viewer.csrf()
viewer.req(audit_page,403,form={"csrf":bad_csrf,"action":"audit_retention","days":"90"})
submit(owner,audit_page,"audit_retention",days="90")
require("Conservazione registro aggiornata" in owner.req(audit_page,200),"audit retention saved")
submit(owner,audit_page,"audit_cleanup",expected=200,days="0",current_password="wrong",current_otp=codes[8])
submit(owner,audit_page,"audit_cleanup",days="0",current_password=PASSWORD,current_otp=codes[8])
require("audit.cleanup" in owner.req(audit_page,200),"manual cleanup records its own audit entry")
# Allarm reset permission and queue retention tested further in migration fixtures.
ac,_=viewer.csrf("/alerts.php")
viewer.req("/alerts.php",403,form={"csrf":ac,"action":"purge"})
submit(owner,"/alerts.php","purge")
require("allarmi chiusi eliminati" in owner.req("/alerts.php?stato=closed",200),"closed alarms purge available to admin")
