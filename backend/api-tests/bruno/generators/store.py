"""Generates the WAFFRLI-Store collection (2026-12-26, phase 6).

    python3 api-tests/bruno/generators/store.py

Keeps .env, fixtures/ and README.md; everything else is rewritten.
"""
import json, os, shutil, textwrap

ROOT = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'WAFFRLI-Store'))
if os.path.isdir(ROOT):
    for entry in os.listdir(ROOT):
        p = os.path.join(ROOT, entry)
        if entry in ('fixtures', '.env', 'README.md'):
            continue
        shutil.rmtree(p) if os.path.isdir(p) else os.remove(p)
os.makedirs(ROOT, exist_ok=True)


def w(path, content):
    full = os.path.join(ROOT, path)
    os.makedirs(os.path.dirname(full), exist_ok=True)
    with open(full, 'w', encoding='utf-8') as handle:
        handle.write(content.strip('\n').rstrip() + '\n')


w('bruno.json', json.dumps({'version': '1', 'name': 'WAFFRLI-Store', 'type': 'collection', 'ignore': ['node_modules', '.git']}, indent=2))
w('collection.bru', '''
meta {
  name: WAFFRLI-Store
}

headers {
  Accept: application/json
  Accept-Language: {{locale}}
}

auth {
  mode: bearer
}

auth:bearer {
  token: {{store_token}}
}

docs {
  WAFFRLI Store Application API (/api/v1/store). Every protected request
  inherits the Bearer token captured by "Authentication / Login (success)".
  The account is created by an administrator (Stores > Store application);
  its password comes from the local, git-ignored .env file. See README.md.
}
''')
for name, url in {'Local': 'http://localhost:8080', 'Shared-Dev': 'https://dev-api.example.invalid'}.items():
    w(f'environments/{name}.bru', f'''
vars {{
  base_url: {url}
  locale: en
  store_username: {{{{process.env.WAFFRLI_STORE_USERNAME}}}}
  store_password: {{{{process.env.WAFFRLI_STORE_PASSWORD}}}}
  foreign_store_order_id: {{{{process.env.WAFFRLI_FOREIGN_STORE_ORDER_ID}}}}
}}
vars:secret [
  store_token
]
''')
w('.env.example', '''
# Copy to .env (git-ignored) in this folder. Bruno reads it as process.env.
# Never commit real user names, passwords or tokens.
WAFFRLI_STORE_USERNAME=
# The password chosen after the first sign-in, not the temporary one.
WAFFRLI_STORE_PASSWORD=
# An order of ANOTHER store or of a branch without the application (answers 404).
WAFFRLI_FOREIGN_STORE_ORDER_ID=
''')
w('.gitignore', '.env')

FOLDERS = ['Authentication', 'Account and Sessions', 'Dashboard', 'Orders', 'Order Actions', 'Catalog Availability', 'Branch Pause', 'Notifications', 'Device Tokens', 'Realtime', 'Logout']
for n, name in enumerate(FOLDERS, 1):
    w(f'{n:02d} {name}/folder.bru', f'meta {{\n  name: {name}\n  seq: {n}\n}}')
SEQ = {}

ENVELOPE = '''
test("standard envelope", function () {
  const b = res.getBody();
  expect(b).to.include.all.keys("data", "status", "error", "statusCode");
  expect(b.statusCode).to.equal(res.getStatus());
});'''


def status(*codes, extra=''):
    """A successful answer is checked in full; a request without data of its own may also answer the listed refusals."""
    if len(codes) == 1:
        head = f'test("HTTP {codes[0]}", function () {{\n  expect(res.getStatus()).to.equal({codes[0]});\n}});'
    else:
        head = f'test("HTTP {" or ".join(map(str, codes))}", function () {{\n  expect(res.getStatus()).to.be.oneOf({list(codes)});\n}});'
    return head + ENVELOPE + ('\n' + textwrap.dedent(extra).strip() if extra else '')


def req(folder, name, method, url, tests, body=None, auth='inherit', post='', pre='', docs='', query=None):
    n = FOLDERS.index(folder) + 1
    SEQ[folder] = SEQ.get(folder, 0) + 1
    qs = '?' + '&'.join(f'{k}={v}' for k, v in query.items()) if query else ''
    parts = [f'meta {{\n  name: {name}\n  type: http\n  seq: {SEQ[folder]}\n}}\n',
             f'{method} {{\n  url: {{{{base_url}}}}/api/v1/store/{url}{qs}\n  body: {"none" if body is None else "json"}\n  auth: {auth}\n}}\n']
    if query:
        parts.append('params:query {\n' + ''.join(f'  {k}: {v}\n' for k, v in query.items()) + '}\n')
    if body is not None:
        text = json.dumps(body, indent=2, ensure_ascii=False)
        for number in ('old_revision', 'order_item_id'):
            text = text.replace('"{{' + number + '}}"', '{{' + number + '}}')
        parts.append('body:json {\n' + textwrap.indent(text, '  ') + '\n}\n')
    for block, text in (('script:pre-request', pre), ('script:post-response', post), ('tests', tests), ('docs', docs)):
        if text:
            parts.append(block + ' {\n' + textwrap.indent(textwrap.dedent(text).strip(), '  ') + '\n}\n')
    w(f'{n:02d} {folder}/{name.replace("/", "-")}.bru', '\n'.join(parts))


UUID = 'const { randomUUID } = require("crypto");\nbru.setVar("operation_id", randomUUID());'

F = 'Authentication'
req(F, 'Login - invalid credentials', 'post', 'login', status(401, extra='test("same answer for an unknown user", function () {\n  expect(res.getBody().error_code).to.equal("login_failed");\n});'),
    body={'username': '{{store_username}}', 'password': 'definitely-not-the-password'}, auth='none')
req(F, 'Login (second device)', 'post', 'login', status(200), body={'username': '{{store_username}}', 'password': '{{store_password}}', 'device_id': 'bruno-second-device', 'device_name': 'Second tablet', 'platform': 'android', 'app_version': '1.0.0'}, auth='none',
    docs='Opens a second session, ended later in "Account and Sessions".')
req(F, 'Login (success)', 'post', 'login', status(200, extra='test("account and token", function () {\n  expect(res.getBody().data.token).to.be.a("string");\n  expect(res.getBody().data.account.store.id).to.be.a("number");\n});'),
    body={'username': '{{store_username}}', 'password': '{{store_password}}', 'device_id': 'bruno-device', 'device_name': 'Bruno', 'platform': 'android', 'app_version': '1.0.0'}, auth='none',
    post='const d = res.getBody().data;\nif (d && d.token) {\n  bru.setVar("store_token", d.token);\n  bru.setVar("account_id", d.account.id);\n}',
    docs='When must_change_password is true every other request answers 403 password_change_required until POST password succeeds.')
req(F, 'My account', 'get', 'me', status(200))
req(F, 'Support contacts', 'get', 'support', status(200), auth='none')
req(F, 'App version check', 'get', 'app-version', status(200), auth='none', query={'platform': 'android', 'version': '1.0.0'})
req(F, 'Protected request without a token', 'get', 'dashboard', status(401), auth='none')

F = 'Account and Sessions'
req(F, 'Update profile', 'patch', 'profile', status(200), body={'language': 'en', 'muted_notifications': ['collected']}, docs='Language of the account and optional push kinds to mute. Required notifications (new order, reminder, timeout, cancellation) cannot be muted.')
req(F, 'List my sessions', 'get', 'sessions', status(200), post='const d = res.getBody().data;\nconst other = d && d.sessions ? d.sessions.find(function (s) { return !s.is_current; }) : null;\nif (other) { bru.setVar("other_session_id", other.id); }')
req(F, 'End one session', 'delete', 'sessions/{{other_session_id}}', status(200, 404))
req(F, 'End all other sessions', 'post', 'sessions/revoke-others', status(200))
req(F, 'Change password - wrong current password', 'post', 'password', status(400, 422), body={'current_password': 'definitely-not-the-password', 'password': 'New-Store-Password-2026', 'password_confirmation': 'New-Store-Password-2026'})

F = 'Dashboard'
req(F, 'Dashboard', 'get', 'dashboard', status(200, extra='test("counters and server time", function () {\n  expect(res.getBody().data).to.have.property("server_time");\n});'))

F = 'Orders'
PICK = '''
const d = res.getBody().data;
const ids = d && d.orders ? d.orders.map(function (o) { return o.id; }) : [];
if (ids.length > 0) { bru.setVar("order_id", ids[0]); }
bru.setVar("reject_order_id", ids.length > 1 ? ids[1] : (ids[0] || 0));
'''
req(F, 'New orders waiting for confirmation', 'get', 'orders', status(200), query={'status': 'new', 'per_page': '20'}, post=PICK)
req(F, 'Orders in preparation', 'get', 'orders', status(200), query={'status': 'preparing'}, post='const d = res.getBody().data;\nif (d && d.orders && d.orders.length > 0) {\n  bru.setVar("issue_order_id", d.orders[0].id);\n  bru.setVar("order_number", d.orders[0].order_number);\n}')
req(F, 'All orders in progress', 'get', 'orders', status(200), query={'status': 'active', 'page': '1'})
req(F, 'Search by order number', 'get', 'orders', status(200), query={'search': '{{order_number}}'})
req(F, 'Unknown status filter', 'get', 'orders', status(400), query={'status': 'everything'})
req(F, 'Order details', 'get', 'orders/{{order_id}}', status(200, 404), docs='Opening an order never confirms it.')
req(F, 'Order timeline', 'get', 'orders/{{order_id}}/timeline', status(200, 404))
req(F, "Another store's order", 'get', 'orders/{{foreign_store_order_id}}', status(404, extra='test("stable code", function () {\n  expect(res.getBody().error_code).to.equal("order_not_found");\n});'))

F = 'Order Actions'
req(F, 'Confirm without a preparation time', 'post', 'orders/{{order_id}}/confirm', status(400, 422, 404), body={})
req(F, 'Confirm with 20 minutes', 'post', 'orders/{{order_id}}/confirm', status(200, 404, 409), pre=UUID, body={'preparation_minutes': 20, 'operation_id': '{{operation_id}}'},
    post='const d = res.getBody().data;\nconst f = d && d.order ? d.order.fulfilment : null;\nif (f) { bru.setVar("old_revision", f.revision); }')
req(F, 'Confirm again (repeated tap)', 'post', 'orders/{{order_id}}/confirm', status(200, 404, 409), body={'preparation_minutes': 20, 'operation_id': '{{operation_id}}'}, docs='The same operation_id returns the same order and changes nothing.')
req(F, 'Add 5 minutes', 'post', 'orders/{{order_id}}/preparation', status(200, 404, 409), body={'mode': 'add', 'minutes': 5, 'reason': 'The grill is busy', 'revision': '{{old_revision}}'})
req(F, 'Change from an old screen (conflict)', 'post', 'orders/{{order_id}}/preparation', status(409, 400, 404), body={'mode': 'remaining', 'minutes': 30, 'revision': '{{old_revision}}'}, docs='409 with the current state in data.fulfilment: show it and let the employee decide again.')
req(F, 'Mark ready', 'post', 'orders/{{order_id}}/ready', status(200, 404, 409))
req(F, 'Mark ready again', 'post', 'orders/{{order_id}}/ready', status(200, 404, 409))
req(F, 'Order with an unavailable product', 'get', 'orders/{{reject_order_id}}', status(200, 404), post='const d = res.getBody().data;\nif (d && d.order && d.order.items.length > 0) { bru.setVar("order_item_id", d.order.items[0].id); }')
req(F, 'Reject (product unavailable)', 'post', 'orders/{{reject_order_id}}/reject', status(200, 404, 409), body={'reason': 'product_unavailable', 'order_item_id': '{{order_item_id}}', 'note': 'Out of bread today'}, docs='The order is not cancelled: an administrator decides.')
req(F, 'Report a problem during preparation', 'post', 'orders/{{issue_order_id}}/issue', status(200, 404, 409), body={'reason': 'kitchen_overloaded', 'note': 'One item takes longer than expected'})

F = 'Catalog Availability'
req(F, 'My branches', 'get', 'branches', status(200), post='const d = res.getBody().data;\nif (d && d.branches && d.branches.length > 0) { bru.setVar("branch_id", d.branches[0].id); }')
req(F, 'Products of a branch', 'get', 'branches/{{branch_id}}/products', status(200), query={'per_page': '20'}, post='const d = res.getBody().data;\nif (d && d.products && d.products.length > 0) { bru.setVar("product_id", d.products[0].id); }')
req(F, 'Product unavailable today', 'patch', 'branches/{{branch_id}}/products/{{product_id}}', status(200), body={'is_available': False})
req(F, 'Product available again', 'patch', 'branches/{{branch_id}}/products/{{product_id}}', status(200), body={'is_available': True})
req(F, 'Packages of a branch', 'get', 'branches/{{branch_id}}/packages', status(200), post='const d = res.getBody().data;\nif (d && d.packages && d.packages.length > 0) { bru.setVar("package_id", d.packages[0].id); }')
req(F, 'Package available', 'patch', 'branches/{{branch_id}}/packages/{{package_id}}', status(200, 404), body={'is_available': True})
req(F, 'Price cannot be changed', 'patch', 'branches/{{branch_id}}/products/{{product_id}}', status(400), body={'price': 1})

F = 'Branch Pause'
req(F, 'Pause new orders for 30 minutes', 'post', 'branches/{{branch_id}}/pause', status(200, 403, 409, 422), body={'reason': 'busy', 'minutes': 30})
req(F, 'Open again', 'post', 'branches/{{branch_id}}/resume', status(200, 403, 409))

F = 'Notifications'
req(F, 'List my notifications', 'get', 'notifications', status(200), post='const d = res.getBody().data;\nif (d && d.notifications && d.notifications.length > 0) { bru.setVar("notification_id", d.notifications[0].id); }')
req(F, 'Mark one as read', 'post', 'notifications/{{notification_id}}/read', status(200, 404), docs='Reading never confirms an order and never resolves an alert.')
req(F, 'Mark all as read', 'post', 'notifications/read', status(200), body={})

F = 'Device Tokens'
req(F, 'Register device token', 'post', 'device-tokens', status(200), pre='const { randomBytes } = require("crypto");\nbru.setVar("fcm_token", "bruno-fake-fcm-" + randomBytes(16).toString("hex"));',
    body={'token': '{{fcm_token}}', 'platform': 'android', 'device_id': 'bruno-device', 'device_name': 'Bruno', 'app_version': '1.0.0'}, post='const d = res.getBody().data;\nif (d && d.device_token) { bru.setVar("device_token_id", d.device_token.id); }')
req(F, 'List my devices', 'get', 'device-tokens', status(200))
req(F, 'Refresh a device token', 'patch', 'device-tokens/{{device_token_id}}', status(200), body={'token': '{{fcm_token}}-rotated'})
req(F, 'Remove a device', 'delete', 'device-tokens/{{device_token_id}}', status(200))

F = 'Realtime'
req(F, 'Authorize my channel', 'post', 'broadcasting/auth', 'test("signed", function () {\n  expect(res.getStatus()).to.equal(200);\n  expect(res.getBody().auth).to.be.a("string");\n});', body={'socket_id': '1234.5678', 'channel_name': 'private-store-account.{{account_id}}'}, docs='Raw Pusher answer (not the envelope).')
req(F, "Another account's channel", 'post', 'broadcasting/auth', 'test("refused", function () {\n  expect(res.getStatus()).to.equal(403);\n});', body={'socket_id': '1234.5678', 'channel_name': 'private-store-account.0'})

F = 'Logout'
req(F, 'Logout', 'post', 'logout', status(200))
req(F, 'Request after logout', 'get', 'me', status(401))
print('WAFFRLI-Store:', sum(SEQ.values()), 'requests')
