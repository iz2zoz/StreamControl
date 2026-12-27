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
    def req(self, path, status, *, form=None, body=None, token=None, tls=True, method=None):
        headers = {}
        if tls: headers["X-SC-Test-TLS"] = "yes" # SOLO router CI, non simula TLS reale
        if self.cookie: headers["Cookie"] = self.cookie
        if token: headers["X-StreamControl-Token"] = token
        if form is not None:
            data = urlencode(form); headers["Content-Type"]="application/x-www-form-urlencoded"
        elif body is not None:
            data=json.dumps(body); headers["Content-Type"]="application/json"
        else: data=None
        conn=http.client.HTTPConnection(HOST,PORT,timeout=10)
        conn.request(method or ("POST" if data is not None else "GET"),path,data,headers)
        r=conn.getresponse(); text=r.read().decode("utf-8")
        for key,value in r.getheaders():
            if key.lower()=="set-cookie":
                cookies=SimpleCookie(); cookies.load(value)
                if "streamcontrol_session" in cookies:
                    self.cookie="streamcontrol_session="+cookies["streamcontrol_session"].value
                    if cookies["streamcontrol_session"].value: assert cookies["streamcontrol_session"]["secure"]
        conn.close()
        assert r.status==status, f"{path}: expected {status}, got {r.status} ({text[:300]})"
        return text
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
admin.req("/index.php",403,form={"action":"pair","csrf":"bad","label":"A"})
admin.req("/index.php",303,form={"action":"pair","csrf":csrf,"label":"Regia <test>"})
csrf,html=admin.csrf()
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
