"""Commit observed A6 central execution records; never infer historical hashes."""
import argparse
import hashlib
import json
import os
import re
import tempfile
from pathlib import Path
from AydraMigrationHistory import load_json, safe_path, UUID, SHA, MIGRATION
from AydraDataSnapshot import snapshot, compare_snapshots
from AydraSyncDev import fingerprint


def need(ok, message):
    if not ok:
        raise ValueError(message)


def merge(plan, completed, plan_digest, old=None):
    need(plan.get('version') == 1 and plan.get('kind') == 'a6_maintenance_plan', 'Invalid plan')
    need(completed.get('version') == 1 and completed.get('kind') == 'a6_live_completed', 'Not a live completion')
    intent, result, snap = completed['intent'], completed['result'], plan['snapshot']
    server, run = snap['server_uuid'], plan['run_id']
    need(re.fullmatch(UUID, server) and re.fullmatch(r'[0-9a-f]{32}', run), 'Invalid execution identity')
    need(intent.get('kind') == 'a6_live_intent' and intent.get('mode') == 'dev' and intent.get('run_id') == run and intent.get('server_uuid') == server and intent.get('plan_sha256','').lower() == plan_digest.lower(), 'Intent mismatch')
    need(re.fullmatch(r'sha256:[0-9a-f]{64}', intent['candidate_image']) and re.fullmatch(SHA, intent['runner_sha256']), 'Missing immutable image/runner evidence')
    need(result.get('version') == 1 and result.get('kind') == 'a6_maintenance_result' and result.get('status') == 'verified' and result.get('target') == 'dev' and result.get('run_id') == run and result.get('server_uuid') == server, 'Not an observed live execution')
    need(snap.get('kind') == 'dev_data_state_snapshot' and snap.get('application_proof') is False and snap.get('execution_authorized') is False, 'Invalid initial observation')
    central = snap['databases']['aydra']
    pending = central['pending']
    need(isinstance(pending,list) and len(pending)==len(set(pending)) and result['central_applied']==pending, 'Unexpected applied migrations')
    need(not set(pending) & set(central['applied']), 'Historical enrollment forbidden')
    if old is None:
        old = {'version':1,'mode':'dev','server_uuid':server,'databases':{}}
    need(old.get('version')==1 and old.get('mode')=='dev' and old.get('server_uuid')==server and isinstance(old.get('databases'),dict), 'Registry identity mismatch')
    import copy
    registry = copy.deepcopy(old)
    for db, entry in registry['databases'].items():
        need(db in snap['databases'] and entry['tenant_uuid']==snap['databases'][db]['tenant_uuid'], 'Registry database identity mismatch')
        for name, proof in entry['migrations'].items():
            need(proof.get('evidence')=='observed_application' and re.fullmatch(SHA,proof['sha256']), 'Invalid prior evidence')
            current = snap['databases'][db]['applied'].get(name)
            # Permit an exact idempotent commit of the same completed operation.
            if db=='aydra' and name in pending:
                need(proof.get('run_id')==run and proof['sha256']==snap['sources']['database/migrations/central/'+name+'.php'], 'History collision')
            else:
                need(current is not None and current['current_source_sha256']==proof['sha256'], 'Prior applied history no longer matches')
    if pending:
        entry = registry['databases'].setdefault('aydra',{'tenant_uuid':None,'migrations':{}})
        need(entry['tenant_uuid'] is None,'Invalid central history')
        for name in pending:
            need(re.fullmatch(MIGRATION,name),'Invalid migration name')
            sha = snap['sources']['database/migrations/central/'+name+'.php']
            need(re.fullmatch(SHA,sha),'Invalid migration hash')
            entry['migrations'][name]={'sha256':sha,'evidence':'observed_application','run_id':run,'candidate_image':intent['candidate_image']}
    return registry


def commit(path, obj, old_bytes):
    path = Path(path).absolute()
    safe_path(path.parent)
    if path.exists():
        safe_path(path)
        need(path.is_file() and path.stat().st_nlink==1,'Invalid registry file')
    fd, temp = tempfile.mkstemp(prefix='.a6-history-',dir=path.parent)
    try:
        with os.fdopen(fd,'wb') as f:
            f.write((json.dumps(obj,indent=2,ensure_ascii=True)+'\n').encode('utf-8')); f.flush(); os.fsync(f.fileno())
        need((path.read_bytes() if path.exists() else None)==old_bytes,'Registry changed during commit')
        os.replace(temp,path)
    finally:
        if os.path.exists(temp): os.unlink(temp)


def check_prior(plan, registry):
    if registry is None:
        return
    snap=plan['snapshot']
    need(registry.get('version')==1 and registry.get('mode')=='dev' and registry.get('server_uuid')==snap['server_uuid'] and isinstance(registry.get('databases'),dict),'Registry identity mismatch')
    for db,entry in registry['databases'].items():
        need(db in snap['databases'] and entry['tenant_uuid']==snap['databases'][db]['tenant_uuid'],'Prior database identity mismatch')
        for name,proof in entry['migrations'].items():
            observed=snap['databases'][db]['applied'].get(name)
            need(proof.get('evidence')=='observed_application' and observed is not None and observed['current_source_sha256']==proof['sha256'],'Prior migration changed or disappeared')


def post_snapshot(plan, entries):
    snap=plan['snapshot']
    obs={'version':1,'mode':'dev','server_uuid':snap['server_uuid'],'data_fingerprint':snap['data_fingerprint'],'databases':[]}
    for db,row in snap['databases'].items():
        applied=list(row['applied'])
        if db=='aydra': applied+=row['pending']
        obs['databases'].append({'database':db,'tenant_uuid':row['tenant_uuid'],'schema_version':row['schema_version'],'applied':applied})
    result=snapshot(obs,entries)
    need(not compare_snapshots(result,[snap])['blockers'],'Post-snapshot continuity failed')
    return result


def main():
    p=argparse.ArgumentParser(description=__doc__)
    for arg in ('plan','registry'): p.add_argument('--'+arg,required=True,type=Path)
    p.add_argument('--completed',type=Path)
    p.add_argument('--repo',type=Path)
    p.add_argument('--check',action='store_true')
    p.add_argument('--recovery-snapshot',type=Path)
    a=p.parse_args()
    plan=load_json(a.plan)
    old_bytes=None; old=None
    if a.registry.exists():
        path=safe_path(a.registry.absolute())
        need(path.is_file() and path.stat().st_nlink==1,'Invalid registry source')
        old_bytes=path.read_bytes()
        def unique(pairs):
            out={}
            for k,v in pairs:
                need(k not in out,'Duplicate registry key'); out[k]=v
            return out
        old=json.loads(old_bytes.decode('utf-8-sig'),object_pairs_hook=unique)
    if a.check:
        need(a.completed is None and a.repo is None and a.recovery_snapshot is None,'Invalid check arguments')
        check_prior(plan,old)
        print('[PASS] A6_PRIOR_EXECUTION_HISTORY_CHECKED')
        return
    need(a.completed is not None and a.repo is not None,'Completion and repository required')
    completed=load_json(a.completed)
    registry=merge(plan,completed,hashlib.sha256(a.plan.read_bytes()).hexdigest(),old)
    current=post_snapshot(plan,fingerprint(a.repo.resolve(strict=True)))
    if a.recovery_snapshot is not None:
        import datetime
        path = a.recovery_snapshot.absolute()
        need(plan.get('free_plan_upgrade') is True and not plan.get('seed_additive')
             and not plan.get('seed_country') and not plan['snapshot']['databases']['aydra']['pending'], 'Unsupported recovery')
        recorded_at = datetime.datetime.fromisoformat(completed['recorded_at'].replace('Z', '+00:00'))
        need(recorded_at.tzinfo is not None, 'Invalid completion date')
        name = 'data-snapshot-' + recorded_at.astimezone(datetime.timezone.utc).strftime('%Y%m%d-%H%M%S') + '-' + plan['run_id'] + '.json'
        need(path.parent == a.registry.absolute().parent and path.name == name, 'Invalid recovery snapshot path')
        if path.exists():
            recorded = load_json(path)
            compare_snapshots(current, [recorded])
            comparable = dict(recorded)
            comparable['recorded_at_utc'] = current['recorded_at_utc']
            need(comparable == current, 'Recovery snapshot differs')
        else:
            commit(path, current, None)
            recorded = load_json(path)
            need(recorded == current, 'Recovery snapshot verification failed')
        print('[PASS] A6_RECOVERY_SNAPSHOT_VERIFIED')
        return
    # Country-only executions are retained in the live completion journal, not fake migrations.
    if plan['snapshot']['databases']['aydra']['pending']:
        commit(a.registry,registry,old_bytes)
    import datetime,uuid
    name='data-snapshot-'+datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d-%H%M%S')+'-'+uuid.uuid4().hex+'.json'
    commit(a.registry.parent/name,current,None)
    print('[PASS] A6_OBSERVED_EXECUTION_HISTORY_RECORDED')
    print('[PASS] A6_POST_MAINTENANCE_SNAPSHOT_RECORDED')

if __name__=='__main__': main()
