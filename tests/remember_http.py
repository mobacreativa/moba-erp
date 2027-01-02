"""Disposable CI only: «Mantener sesión iniciada» (cookie de 30 días) y app instalable."""
import urllib.request, urllib.parse, urllib.error, json, re, uuid
BASE = 'http://127.0.0.1:8080/'

class Client:
    """Cliente HTTP mínimo con cookies a mano, para poder copiarlas, quitarlas o manipularlas."""
    def __init__(self, cookies=None):
        self.cookies = dict(cookies or {})
        self.opener = urllib.request.build_opener(NoRedirect)
        self.set_cookies = []
    def open(self, path='', data=None):
        body = None if data is None else urllib.parse.urlencode(data).encode()
        req = urllib.request.Request(BASE + path, data=body, headers={'Cookie': '; '.join(f'{k}={v}' for k, v in self.cookies.items())})
        try: r = self.opener.open(req)
        except urllib.error.HTTPError as e: r = e
        for h in r.headers.get_all('Set-Cookie') or []:
            self.set_cookies.append(h)
            name, value = h.split(';', 1)[0].split('=', 1)
            if value in ('', 'deleted') or 'expires=Thu, 01 Jan 1970' in h or re.search(r'Max-Age=0\b', h): self.cookies.pop(name, None)
            else: self.cookies[name] = value
        self.last_headers = r.headers
        status = r.status
        if status in (301, 302, 303):
            return self.open(r.headers['Location'].lstrip('/'))
        return status, r.read().decode()
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None

def csrf(page): return re.search(r'name="csrf" value="([a-f0-9]+)"', page).group(1)
def logged_in(page): return 'name="username"' not in page and 'Cerrar sesión' in page
def login(user, password, remember):
    c = Client(); _, page = c.open()
    assert 'name="remember"' in page and 'Mantener la sesión iniciada' in page
    data = dict(action='login', csrf=csrf(page), username=user, password=password)
    if remember: data['remember'] = '1'
    status, page = c.open('', data)
    assert status == 200 and logged_in(page), page[:300]
    return c, page

# App instalable: manifiesto, icono para iPhone y etiquetas en la cabecera.
c = Client(); _, page = c.open()
assert '<link rel="manifest" href="/manifest.json">' in page and 'apple-touch-icon' in page and 'apple-mobile-web-app-capable' in page
status, manifest = c.open('manifest.json'); m = json.loads(manifest)
assert status == 200 and m['display'] == 'standalone' and m['start_url'] == '/'
for icon in ('apple-touch-icon.png', 'icon-192.png', 'icon-512.png'):
    req = urllib.request.urlopen(BASE + icon); assert req.status == 200 and req.read(8) == b'\x89PNG\r\n\x1a\n'

# Sin la casilla no se crea la cookie persistente.
plain, _ = login('ci-admin', 'ci-password-only', False)
assert 'moba_remember' not in plain.cookies

# Con la casilla: cookie HttpOnly de 30 días; otro «dispositivo» con solo esa cookie entra sin contraseña.
admin, page = login('ci-admin', 'ci-password-only', True)
header = admin.set_cookies
token = admin.cookies['moba_remember']
assert re.fullmatch(r'[a-f0-9]{24}:[a-f0-9]{64}', urllib.parse.unquote(token))  # PHP codifica «:» como %3A
assert any('moba_remember=' in h and 'HttpOnly' in h and 'SameSite=Lax' in h and 'Max-Age=2592000' in h for h in header), header
phone = Client({'moba_remember': token})
status, phone_page = phone.open()
assert status == 200 and logged_in(phone_page), 'la cookie persistente no restaura la sesión'
assert 'PHPSESSID' in phone.cookies
# La nueva sesión sirve para la API (con su CSRF).
status, body = phone.open('?api=team_load'); assert status == 200 and json.loads(body)['ok']

# Cookie manipulada: no entra y se borra.
forged = Client({'moba_remember': token[:-1] + ('0' if token[-1] != '0' else '1')})
_, page = forged.open(); assert not logged_in(page) and 'moba_remember' not in forged.cookies

# Cerrar sesión anula la llave en todos los sitios donde se copió.
status, page = phone.open('', dict(action='logout', csrf=csrf(phone_page)))
assert 'moba_remember' not in phone.cookies
_, page = Client({'moba_remember': token}).open(); assert not logged_in(page)

# Usuario normal: desactivarlo invalida su llave.
name = 'remember-' + uuid.uuid4().hex[:6]
admin2, page = login('ci-admin', 'ci-password-only', False)
status, body = admin2.open('?api=team_load'); t = json.loads(body)['data']['csrf']
status, body = admin2.open('?api=team_user', dict(csrf=t, payload=json.dumps(dict(username=name, name=name, password='remember-test-password', role='production', active=True))))
user = json.loads(body)['data']; assert status == 200, body
worker, _ = login(name, 'remember-test-password', True)
wtoken = worker.cookies['moba_remember']
_, page = Client({'moba_remember': wtoken}).open(); assert logged_in(page)
user.update(active=False)
status, body = admin2.open('?api=team_user', dict(csrf=t, payload=json.dumps(user))); assert status == 200, body
_, page = Client({'moba_remember': wtoken}).open(); assert not logged_in(page), 'usuario desactivado sigue entrando'
print('Remember: cookie 30 días, restauración, manipulación, cierre de sesión, desactivación y app instalable OK')
