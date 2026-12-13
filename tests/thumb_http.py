"""Miniaturas de proveedor: solo con sesión, solo orígenes permitidos y tamaños previstos (sin red externa)."""
import http.cookiejar, re, urllib.error, urllib.parse, urllib.request

BASE = 'http://127.0.0.1:8080/'
def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), urllib.request.ProxyHandler({}))
def status(c, path, data=None):
    try:
        r = c.open(BASE + path, None if data is None else urllib.parse.urlencode(data).encode())
    except urllib.error.HTTPError as e:
        r = e
    return r.status, r.read().decode(errors='replace')
img = urllib.parse.quote('https://s3-eu-west-1.amazonaws.com/resources.jhktshirt.com/pictures/catalogue/x.jpg')
anon = client()
assert status(anon, '?thumb=1&w=96&u=' + img)[0] == 403
admin = client()
_, page = status(admin, '')
token = re.search(r'name="csrf" value="([a-f0-9]+)"', page).group(1)
status(admin, '', {'action': 'login', 'csrf': token, 'username': 'ci-admin', 'password': 'ci-password-only'})
for bad in ['https://evil.example.com/a.jpg', 'http://static.gorfactory.es/a.jpg', 'https://static.gorfactory.es/../a.jpg', 'javascript:alert(1)', '']:
    assert status(admin, '?thumb=1&w=96&u=' + urllib.parse.quote(bad))[0] == 404, bad
assert status(admin, '?thumb=1&w=5000&u=' + img)[0] == 404
print('Thumbs: sesión, orígenes permitidos y tamaños OK')
