"""Disposable MySQL + PHP storefront integration. Never connects to hosting."""
import contextlib, http.client, json, os, pathlib, shutil
import socket, subprocess, tempfile, time
import datetime, http.server, ssl, threading
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.x509.oid import NameOID

ROOT = pathlib.Path(__file__).resolve().parents[1]
PHP = os.getenv("PHP_BIN", "php")
MYSQL = os.getenv("MYSQL_BIN", "mysql")
MYSQLD = os.getenv("MYSQLD_BIN", "mysqld")
origin = "https://staging.aishufoods.com"

def staff_service(tmp, stack):
    staff = "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"
    class Identity(http.server.BaseHTTPRequestHandler):
        def do_POST(self):
            assert self.path == "/rest/v1/rpc/get_current_admin_identity"
            active = self.headers.get("Authorization") == "Bearer local-staff"
            response = json.dumps(dict(user_id=staff, role="admin", is_active=active, status="active" if active else "revoked")).encode()
            self.send_response(200)
            self.send_header('Content-Length',str(len(response)))
            self.end_headers()
            self.wfile.write(response)
        def log_message(self,*args):
            pass
    key=rsa.generate_private_key(public_exponent=65537,key_size=2048)
    name=x509.Name([x509.NameAttribute(NameOID.COMMON_NAME,"localhost")])
    now=datetime.datetime.now(datetime.timezone.utc)
    cert=(x509.CertificateBuilder().subject_name(name).issuer_name(name).public_key(key.public_key())
          .serial_number(x509.random_serial_number()).not_valid_before(now-datetime.timedelta(minutes=5))
          .not_valid_after(now+datetime.timedelta(days=1)).add_extension(x509.SubjectAlternativeName([x509.DNSName("localhost")]),False)
          .add_extension(x509.BasicConstraints(ca=True,path_length=None),True).sign(key,hashes.SHA256()))
    ca=tmp/"ca.pem"; ca.write_bytes(cert.public_bytes(serialization.Encoding.PEM))
    pem=tmp/"tls.key"; pem.write_bytes(key.private_bytes(serialization.Encoding.PEM,serialization.PrivateFormat.PKCS8,serialization.NoEncryption()))
    remote=stack.enter_context(http.server.ThreadingHTTPServer(("127.0.0.1",0),Identity))
    ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);ctx.load_cert_chain(ca,pem)
    remote.socket=ctx.wrap_socket(remote.socket,server_side=True)
    threading.Thread(target=remote.serve_forever,daemon=True).start();stack.callback(remote.shutdown)
    return staff,remote.server_port,ca

def port():
    with socket.socket() as s:
        s.bind(("127.0.0.1",0))
        return s.getsockname()[1]

def run(tmp,stack):
    dbport,webport=port(),port()
    dbdir=tmp/"db"
    subprocess.run([MYSQLD,"--no-defaults","--initialize-insecure",f"--datadir={dbdir}"],check=True)
    def server(args, cwd=None):
        proc=subprocess.Popen(args,cwd=cwd,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        def stop():
            if proc.poll() is None: proc.terminate()
            proc.wait(timeout=15)
        stack.callback(stop)
    server([MYSQLD,"--no-defaults",f"--datadir={dbdir}","--bind-address=127.0.0.1",f"--port={dbport}","--mysqlx=OFF"])
    cli=[MYSQL,"--no-defaults","-h127.0.0.1",f"-P{dbport}","-uroot","-BN"]
    def sql(statement):
        return subprocess.run(cli,input=statement,text=True,capture_output=True,check=True).stdout.strip()
    for i in range(60):
        try:
            sql("SELECT 1")
            break
        except subprocess.CalledProcessError:
            time.sleep(.25)
    admin_cli = str(pathlib.Path(MYSQLD).with_name("mysqladmin.exe" if os.name=="nt" else "mysqladmin"))
    stack.callback(lambda: subprocess.run([admin_cli,"--no-defaults","-h127.0.0.1",f"-P{dbport}","-uroot","shutdown"],check=True))
    dbname="u940862506_aishustg"
    sql(f"CREATE DATABASE {dbname};"+(ROOT/"migration/hostinger/001_new_store.sql").read_text(encoding="utf8"))
    cli.append(dbname)
    sql((ROOT/"migration/hostinger/003_customer_auth.sql").read_text(encoding="utf8"))
    for migration in ("002_storefront_content.sql","004_order_management.sql","005_customer_recovery_code.sql","staging_cod_test_product.sql","006_catalog_management.sql"):
        sql((ROOT/"migration/hostinger"/migration).read_text(encoding="utf8"))
    api=tmp/"public"/"api"
    api.mkdir(parents=True)
    for file in (ROOT/"hostinger/server").glob("*.php"):
        shutil.copy(file,api)
    dsn=f"mysql:host=127.0.0.1;port={dbport};dbname={dbname};charset=utf8mb4"
    ini=tmp/"aishu-store.ini"
    ini.write_text(f'dsn="{dsn}"\nusername=root\npassword=""\nAPP_BASE_URL="{origin}"\n')
    staff,staff_port,ca=staff_service(tmp,stack)
    # Use a relative CA filename so PHP CLI parses it identically on paths containing spaces.
    with ini.open('a') as f:
        f.write(f'auth_url="https://localhost:{staff_port}"\npublishable_key="local-public"\n')
        for group in ('catalog_admin_ids','order_admin_ids','storefront_admin_ids'): f.write(f'{group}[]="{staff}"\n')
    # Simulate the TLS terminator only on this loopback-only test server.
    router=tmp/"router.php"
    router.write_text("<?php if (isset($_SERVER['HTTP_X_TEST_TLS'])) $_SERVER['HTTPS']='on'; require __DIR__.'/public/api/store.php';")
    server([PHP,"-d","curl.cainfo=ca.pem","-S",f"127.0.0.1:{webport}",router.name],cwd=tmp)
    def req(action,body=None,cookie=None,status=200,source=origin,tls=True,staff=None):
        headers={"Host":"staging.aishufoods.com","Origin":source,"Content-Type":"application/json"}
        if staff: headers["Authorization"]="Bearer "+staff
        if tls: headers["X-Test-TLS"]="on"
        if cookie: headers["Cookie"]=cookie
        conn=http.client.HTTPConnection("127.0.0.1",webport,timeout=10)
        conn.request("POST" if body is not None else "GET","/api/store.php?action="+action,json.dumps(body) if body is not None else None,headers)
        response=conn.getresponse()
        raw=response.read()
        if not raw.startswith((b"{",b"[")): raise AssertionError(raw[:500])
        value=json.loads(raw)
        assert response.status==status,(action,response.status,value)
        cookie=response.getheader("Set-Cookie","")
        conn.close()
        return value,cookie
    pw="Long test passphrase 17"
    account=dict(email="customer@example.invalid",name="Customer",password=pw,confirm=pw)
    def login(p=pw,status=200):
        return req("auth-login",dict(email=account["email"],password=p,remember=True),status=status)[1]
    req("auth-register",account,tls=False,status=403)
    req("auth-register",account,source="https://other.invalid",status=403)
    req("auth-register",dict(account,confirm="different"),status=422)
    req("auth-register",account)
    req("auth-register",dict(account,email=account["email"].upper()))
    assert sql("SELECT COUNT(*) FROM store_customers")=="1"
    assert sql("SELECT password_hash FROM store_customers").startswith(("$argon2id$","$2y$"))
    login("incorrect",401)
    cookie=login()
    assert all(x in cookie.lower() for x in ("secure","httponly","samesite=lax","max-age="))
    c=cookie.split(";")[0]
    req("orders",status=401)
    req("auth-logout",{},c)
    req("profile",cookie=c,status=401)
    c=login().split(";")[0]
    req("add-address",dict(label="Home",address="Test address",city="Test",pincode="520001"),c)
    assert len(req("addresses",cookie=c)[0])==1
    other=dict(account,email="second@example.invalid")
    req("auth-register",other)
    second=req("auth-login",other)[1].split(";")[0]
    assert req("addresses",cookie=second)[0]==[]
    assert req("catalog")[0][0]["id"] == "staging-cod-test-20261207"
    assert req("home-sections")[0] == []
    assert req("store-settings")[0]["logoUrl"] is None
    req("staff-orders",cookie=c,status=403)
    cart=dict(customer=dict(name="QA Customer",phone="9000000000"), delivery_address=dict(address="Do not ship",city="Test",pincode="520001",deliveryNotes="Keep for pickup"),
              payment_method="COD",items=[dict(product_id="staging-cod-test-20261207",selected_weight="250g",quantity=1)],
              idempotency_key="auth-checkout",expected_total_paise=14900)
    req("checkout",cart,status=401)
    req("checkout",dict(cart,expected_customer_id="different-account"),c,status=409)
    assert sql("SELECT COUNT(*) FROM store_orders")=="0"
    assert req("catalog")[0][0]["inventory_count"]==5
    req("checkout",dict(cart,expected_total_paise=1),c,status=409)
    order=req("checkout",cart,c)[0]
    assert req("checkout",cart,c)[0]["order_id"]==order["order_id"]
    assert sql("SELECT customer_id FROM store_orders")==req("auth-session",cookie=c)[0]["user"]["id"]
    history=req("orders",cookie=c)[0]
    assert history[0]["delivery_address_json"]["deliveryNotes"]=="Keep for pickup"
    assert len(history)==1 and history[0]["order_items"][0]["quantity"]==1 and float(history[0]["grand_total"])==149
    assert req("orders",cookie=second)[0]==[]
    cancel=dict(id=order["order_id"],reason="Test cancellation")
    req("cancel-own-order",cancel,second,status=404)
    req("staff-edit-order",dict(id=order["order_id"],status="shipped"),c,status=403)
    req("cancel-own-order",cancel,c)
    req("cancel-own-order",cancel,c)
    assert req("catalog")[0][0]["inventory_count"]==5
    assert req("orders",cookie=c)[0][0]["cancel_reason"]=="Test cancellation"
    admin = dict(staff="local-staff")
    req("staff-orders",staff="local-revoked",status=403)
    assert req("staff-orders",**admin)[0][0]["id"]==order["order_id"]
    product="staging-cod-test-20261207"
    req("product-edit",dict(id=product,isHidden=True),**admin)
    req("checkout",dict(cart,idempotency_key="hidden"),c,status=409)
    req("product-edit",dict(id=product,isHidden=False),**admin)
    req("adjust-stock",dict(id=product,mode="add",quantity=2,note="QA stock"),**admin)
    assert req("stock-history",**admin)[0][0]["newStock"]==7
    assert req("catalog")[0][0]["inventory_count"]==7
    req("category-create",dict(id="new",name="New"),**admin)
    req("category-edit",dict(id="new",name="Renamed"),**admin)
    assert "Renamed" in [v["name"] for v in req("categories")[0]]
    req("category-delete",dict(id="new"),**admin)
    settings=dict(codEnabled=True,orderAcceptanceStatus="paused",minOrderAmount=0,freeShippingThreshold=50)
    req("store-settings",dict(storeInfo=settings,logoUrl="/logo.png"),**admin)
    req("checkout",dict(cart,idempotency_key="paused"),c,status=409)
    settings["orderAcceptanceStatus"]="open"
    req("store-settings",dict(storeInfo=settings),**admin)
    assert req("store-settings")[0]["storeInfo"]==settings
    second_order=req("checkout",dict(cart,idempotency_key="second",expected_total_paise=10000),second)[0]
    req("staff-edit-order",dict(id=second_order["order_id"],status="processing",days=5,notes="Private staff note"),**admin)
    assert any(o["admin_notes"]=="Private staff note" for o in req("staff-orders",**admin)[0])
    assert "admin_notes" not in req("orders",cookie=c)[0][0]
    req("staff-cancel-order",dict(id=second_order["order_id"],reason="QA complete"),**admin)
    for pos in range(2):
        req("home-sections",dict(section=dict(id=str(pos),title="Section",productIds=[product]),displayOrder=pos),**admin)
    req("reorder-home-sections",dict(ids=["1","0"]),**admin)
    assert [s["id"] for s in req("home-sections")[0]]==["1","0"]
    req("remove-home-section",dict(id="1"),**admin)
    req("hero-banners",dict(banners=[dict(id="slide")]),**admin)
    assert req("hero-banners")[0]==[dict(id="slide")]
    req("hero-banners",dict(banners=[]),**admin)
    assert req("hero-banners")[0]==[]
    print("PASS staff roles, catalog changes, categories, inventory history, checkout policy, staff order updates, section reordering and banner readback")
    change = "auth-change-password"
    code_action = "auth-recovery-code"
    recover = "auth-recover"
    new = "A different test passphrase"
    change_body = dict(currentPassword=pw, password=new, confirm=new)
    def issue(cookie, password):
        return req(code_action, dict(currentPassword=password), cookie)[0]["recoveryCode"]
    def recovery(code):
        return dict(email=account["email"], recoveryCode=code, password=pw, confirm=pw)

    req("auth-forgot", dict(email=account["email"]), status=404)
    req("auth-reset", dict(token="0"*64), status=404)
    req(change, change_body, status=401)
    req(change, change_body, c, source="https://other.invalid", status=403)
    req(change, dict(change_body,currentPassword="incorrect"), c, status=403)
    req(change, dict(change_body,confirm="incorrect"), c, status=422)
    req(change, dict(change_body,password=pw,confirm=pw), c, status=422)
    req(code_action, dict(currentPassword="incorrect"), c, status=403)
    retired = issue(c, pw)
    alternate = login().split(";")[0]
    req(change, change_body, c)
    for stale in (c, alternate):
        req("profile", cookie=stale, status=401)
    login(pw, 401)
    c = login(new).split(";")[0]
    req(recover, recovery(retired), status=400)
    retired = issue(c,new)
    code = issue(c,new)
    req(recover, recovery(retired), status=400)
    req(recover, dict(recovery(code),email=other["email"]), status=400)
    req(recover, dict(recovery(code),recoveryCode=""), status=400)
    req(recover, recovery(code))
    req(recover, recovery(code), status=400)
    req(recover, recovery(code), status=429)
    req("profile", cookie=c, status=401)
    login(new,401)
    c = login().split(";")[0]
    assert req("orders",cookie=c)[0][0]["id"]==order["order_id"]
    assert len(req("addresses",cookie=c)[0])==1
    assert req("auth-session",cookie=second)[0]["user"]["email"]==other["email"]
    assert sql("SELECT COUNT(*) FROM customer_reset_mail_queue")=="0"
    assert sql("SELECT COUNT(*) FROM customer_password_resets")=="0"
    print("PASS customer registration, login, logout, profile isolation, checkout, cancellation, password change, offline recovery, rotation, replay rejection, rate limiting and session revocation")

if __name__=="__main__":
    base=ROOT/".temp"
    base.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(dir=base, ignore_cleanup_errors=True) as td, contextlib.ExitStack() as stack:
        run(pathlib.Path(td),stack)
