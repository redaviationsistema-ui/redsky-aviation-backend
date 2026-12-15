#!/usr/bin/env python3
"""Local-only HTTP financial circuit; never calls Stripe or writes payment state in SQL."""
import json, os, pathlib, re, subprocess, sys, urllib.error, urllib.request, uuid

root = pathlib.Path(__file__).resolve().parents[2]
manifest_path = pathlib.Path(sys.argv[1]).resolve()
private = (root / 'storage/app/private').resolve()
if not manifest_path.is_relative_to(private) or manifest_path.stat().st_mode & 0o077:
    raise SystemExit('refusing non-private fixture manifest')
manifest = json.loads(manifest_path.read_text())
if os.getenv('APP_ENV') != 'testing' or os.getenv('EMPTY_LEG_LOCAL_PAYMENT_GATEWAY') != 'file' or manifest.get('database') != 'empty_legs_8a_tests':
    raise SystemExit('refusing non-isolated payment simulation')
if os.getenv('DATABASE_URL') or os.getenv('DB_URL') or os.getenv('DB_CONNECTION') != 'pgsql' \
        or os.getenv('DB_HOST') != '127.0.0.1' or os.getenv('DB_PORT') != '5432' \
        or os.getenv('DB_DATABASE') != 'empty_legs_8a_tests' \
        or os.getenv('DB_USERNAME') != 'sky_legs_7a_local' \
        or os.getenv('PGOPTIONS') != '-c timezone=UTC':
    raise SystemExit('refusing inherited or remote database URL/target')
base = 'http://127.0.0.1:8765/api/v1'
accounts = {(a['role'], a['label']): a for a in manifest['accounts']}

def call(method, path, token=None, body=None, idem=None):
    headers = {'Accept':'application/json','Content-Type':'application/json'}
    if token: headers['Authorization'] = 'Bearer '+token
    if idem: headers['Idempotency-Key'] = idem
    req = urllib.request.Request(base+path, method=method, headers=headers,
        data=json.dumps(body).encode() if body is not None else None)
    try: response = urllib.request.urlopen(req, timeout=20)
    except urllib.error.HTTPError as err: response = err
    text = response.read().decode()
    try: payload = json.loads(text)
    except Exception: payload = {'raw':'non_json'}
    if not 200 <= response.status < 300: raise RuntimeError(f'{method} {path} HTTP {response.status}: {payload}')
    return payload

def validated_attempt_uuid(value):
    if not isinstance(value, str) or not re.fullmatch(r'[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}', value):
        raise RuntimeError('local API returned an invalid payment attempt UUID')
    return value

def login(role, label): return call('POST','/auth/login',body={'email':accounts[(role,label)]['email'],'password':accounts[(role,label)]['password']})['token']

client = login('client','A'); client_b = login('client','B'); provider = login('provider','A'); admin_read = login('admin','read'); finance = login('admin','finance')
leg_id = manifest['empty_leg_id']
booking = call('POST',f'/client/empty-legs/{leg_id}/bookings',client,{'quantity':2},'8a1-fin-book-'+str(uuid.uuid4()))['booking']
booking_id = booking['id']
call('PUT',f'/client/empty-leg-bookings/{booking_id}/passengers',client,{'passengers':[{'full_name':'Passenger Test One'},{'full_name':'Passenger Test Two'}]})
availability = call('GET',f'/client/empty-leg-bookings/{booking_id}/payment-availability',client)['availability']
deposit_action = next((x for x in availability['actions'] if x.get('purpose') == 'deposit'), None) if isinstance(availability['actions'], list) else availability['actions'].get('deposit')
assert deposit_action and deposit_action['amount_minor'] == 245000, availability

def intent(purpose):
    result = call('POST',f'/client/empty-leg-bookings/{booking_id}/payment-intents',client,{'purpose':purpose},'8a1-'+purpose+'-'+str(uuid.uuid4()))
    payment = result['payment']
    payment_id = validated_attempt_uuid(payment.get('id'))
    cmd = "app(\\App\\Servicios\\EmptyLegs\\EmptyLegPaymentGateway::class)->markAttemptSucceeded(%r);" % payment_id
    env = os.environ.copy()
    env.update({'DB_CONNECTION':'pgsql','DB_HOST':'127.0.0.1','DB_PORT':'5432','DB_DATABASE':'empty_legs_8a_tests','DB_USERNAME':'sky_legs_7a_local','DATABASE_URL':'','DB_URL':'','PGOPTIONS':'-c timezone=UTC'})
    subprocess.run(['php','artisan','tinker','--execute='+cmd],cwd=root,env=env,check=True,stdout=subprocess.DEVNULL)
    reconciled = call('POST',f'/client/empty-leg-bookings/{booking_id}/payments/{payment["id"]}/reconcile',client,{})
    assert reconciled['payment']['status'] == 'succeeded'
    return payment

deposit = intent('deposit')
assert call('GET',f'/client/empty-leg-bookings/{booking_id}',client)['booking']['status'] == 'confirmed'
# Outbox delivery is an explicit application command; dispatch it through Laravel
# so this assertion exercises real in-app notification processing without email/push.
env = os.environ.copy()
env.update({'DB_CONNECTION':'pgsql','DB_HOST':'127.0.0.1','DB_PORT':'5432','DB_DATABASE':'empty_legs_8a_tests','DB_USERNAME':'sky_legs_7a_local','DATABASE_URL':'','DB_URL':'','PGOPTIONS':'-c timezone=UTC','EMPTY_LEG_NOTIFICATIONS_ENABLED':'true','EMPTY_LEG_PUSH_ENABLED':'false','EMPTY_LEG_EMAIL_ENABLED':'false'})
subprocess.run(['php','artisan','skygroup:process-empty-leg-notifications','--limit=100'],cwd=root,env=env,check=True,stdout=subprocess.DEVNULL)
subprocess.run(['php','artisan','queue:work','--queue=empty-legs-notifications','--stop-when-empty','--tries=1'],cwd=root,env=env,check=True,stdout=subprocess.DEVNULL)
notifications = call('GET','/client/empty-leg-notifications/unread-count',client)
assert int(notifications.get('unread_count',0)) >= 1
client_notification_page = call('GET','/client/empty-leg-notifications?per_page=100',client)['notifications']['data']
client_booking_events = [row for row in client_notification_page if str((row.get('payload') or row.get('data') or {}).get('booking_id')) == str(booking_id)]
assert any(row['type'] == 'empty_legs.booking.confirmed' for row in client_booking_events)
provider_notification_page = call('GET','/operator/empty-leg-notifications?per_page=100',provider)['notifications']['data']
assert any(row['type'] == 'empty_legs.payment.verified' and str((row.get('payload') or row.get('data') or {}).get('booking_id')) == str(booking_id) for row in provider_notification_page)
notification_id = next(row['id'] for row in client_booking_events if row['type'] == 'empty_legs.booking.confirmed')
call('POST',f'/client/empty-leg-notifications/{notification_id}/read',client,{})
assert call('GET','/client/empty-leg-notifications/unread-count',client)['unread_count'] == int(notifications['unread_count']) - 1
assert call('GET',f'/operator/empty-leg-bookings/{booking_id}/payments',provider)['payments']
assert call('GET','/operator/empty-legs/financial-summary',provider)['currencies']
assert call('GET','/admin/empty-legs/financial-summary',admin_read)['currencies']
capabilities = call('GET','/admin/empty-legs/financial-capabilities',admin_read)['capabilities']
assert capabilities['can_view_financials'] is True and capabilities['can_request_refunds'] is False
try: call('GET','/admin/empty-legs/financial-capabilities',provider)
except RuntimeError as exc: assert 'HTTP 403' in str(exc)
else: raise AssertionError('provider unexpectedly read admin financial capabilities')
try: call('GET','/admin/empty-legs/financial-capabilities',client)
except RuntimeError as exc: assert 'HTTP 403' in str(exc)
else: raise AssertionError('client unexpectedly read admin financial capabilities')
try: call('GET',f'/client/empty-leg-bookings/{booking_id}',client_b)
except RuntimeError as exc: assert 'HTTP 404' in str(exc)
else: raise AssertionError('other client unexpectedly read booking')
balance = intent('balance')
payment_uuid = balance['id']
refund_body = {'amount_minor':122500,'reason':'Prueba de reembolso parcial local'}
try: call('POST',f'/admin/empty-leg-payments/{payment_uuid}/refunds',admin_read,refund_body,'8a1-denied-'+str(uuid.uuid4()))
except RuntimeError as exc: assert 'HTTP 403' in str(exc)
else: raise AssertionError('read-only administrator unexpectedly created a refund')
refund = call('POST',f'/admin/empty-leg-payments/{payment_uuid}/refunds',finance,refund_body,'8a1-refund-'+str(uuid.uuid4()))['refund']
assert refund['amount_minor'] == 122500
call('POST',f'/admin/empty-leg-refunds/{refund["id"]}/reconcile',finance,{})
summary = call('GET',f'/client/empty-leg-bookings/{booking_id}',client)['booking']['financial']
assert summary['paid_minor'] == 490000 and summary['refunded_minor'] == 122500 and summary['net_paid_minor'] == 367500

# Recovery uses the persisted attempt UUID; neither the HTTP client nor this harness stores its secret.
recovery_booking = call('POST',f'/client/empty-legs/{leg_id}/bookings',client,{'quantity':1},'8a1-recovery-book-'+str(uuid.uuid4()))['booking']
recovery_id = recovery_booking['id']
call('PUT',f'/client/empty-leg-bookings/{recovery_id}/passengers',client,{'passengers':[{'full_name':'Recovery Test Passenger'}]})
created = call('POST',f'/client/empty-leg-bookings/{recovery_id}/payment-intents',client,{'purpose':'deposit'},'8a1-recovery-'+str(uuid.uuid4()))
recovery_payment = created['payment']
recovery_payment['id'] = validated_attempt_uuid(recovery_payment.get('id'))
assert recovery_payment['status'] == 'requires_action' and created['client_secret']
attempts_before_recovery = call('GET',f'/client/empty-leg-bookings/{recovery_id}/payments',client)['payments']
recovered = call('POST',f'/client/empty-leg-bookings/{recovery_id}/payments/{recovery_payment["id"]}/recover',client,{})
assert recovered['client_secret'] == created['client_secret']
attempts_after_recovery = call('GET',f'/client/empty-leg-bookings/{recovery_id}/payments',client)['payments']
assert [row['id'] for row in attempts_after_recovery] == [row['id'] for row in attempts_before_recovery]
try: call('POST',f'/client/empty-leg-bookings/{recovery_id}/payments/{recovery_payment["id"]}/recover',client_b,{})
except RuntimeError as exc: assert 'HTTP 404' in str(exc)
else: raise AssertionError('foreign client unexpectedly recovered the attempt')
env = os.environ.copy()
env.update({'DB_CONNECTION':'pgsql','DB_HOST':'127.0.0.1','DB_PORT':'5432','DB_DATABASE':'empty_legs_8a_tests','DB_USERNAME':'sky_legs_7a_local','DATABASE_URL':'','DB_URL':'','PGOPTIONS':'-c timezone=UTC'})
cmd = "app(\\App\\Servicios\\EmptyLegs\\EmptyLegPaymentGateway::class)->markAttemptSucceeded(%r);" % recovery_payment['id']
subprocess.run(['php','artisan','tinker','--execute='+cmd],cwd=root,env=env,check=True,stdout=subprocess.DEVNULL)
call('POST',f'/client/empty-leg-bookings/{recovery_id}/payments/{recovery_payment["id"]}/reconcile',client,{})
try: call('POST',f'/client/empty-leg-bookings/{recovery_id}/payments/{recovery_payment["id"]}/recover',client,{})
except RuntimeError as exc: assert 'HTTP 409' in str(exc) and 'payment_attempt_not_actionable' in str(exc)
else: raise AssertionError('successful attempt unexpectedly recovered')
print(json.dumps({'http_financial_circuit':'passed','booking_id':booking_id,'deposit_minor':245000,'balance_minor':245000,'gross_paid_minor':490000,'refunded_minor':122500,'net_minor':367500,'refund_status':refund['status'],'attempt_recovery':'owner_passed_foreign_and_succeeded_rejected'}))
