"""Account navigation must not choose a plan or renew a free period."""
from pathlib import Path
import runpy, tempfile, sqlite3

app=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
with tempfile.TemporaryDirectory() as tmp:
    site=Path(tmp)
    app['seed'](site)
    app['cli'](site, "sf_entitlements_ensure_schema();sf_account_data_ensure_schema();sf_billing_ensure_schema();")
    with app['server'](site) as base, sqlite3.connect(site/'fixture.sqlite') as db:
        client=app['Client'](base)
        client.login('listener')
        def read():
            return client.json('api/account.php')['entitlement']
        def grants():
            return [db.execute('SELECT * FROM '+table+' WHERE user_id=2').fetchall()
                    for table in ['user_subscriptions','user_trial_history','token_ledger','user_library']]
        for public in (0,1):
            db.execute('UPDATE subscription_packages SET is_public=?',(public,))
            db.commit()
            before=grants()
            assert client.get('api/agent-scene.php?models=1')[0]==403
            for _ in range(2):
                data=read()
                assert data['subscription'] is None and data['balance']==0
            assert grants()==before
            assert not client.json('api/auth.php?entry=agent')['agentAccess']
            print('PASS unassigned listener, public plans',public)
        db.execute('UPDATE subscription_packages SET trial_days=0, monthly_price_cents=0, monthly_tokens=10')
        db.commit()
        app['cli'](site, 'sf_enroll_user(2,null);')
        db.execute("UPDATE user_subscriptions SET current_period_end='2001-01-01T00:00:00Z' WHERE user_id=2")
        db.commit()
        before=grants()
        assert read()['subscription']['status']=='active'
        assert read()['balance']==10 and grants()==before
        print('PASS explicit enrollment, no renewal or duplicate grant during account navigation')
