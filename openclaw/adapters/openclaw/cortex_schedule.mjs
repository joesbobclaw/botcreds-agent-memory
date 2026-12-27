import { execFile } from 'node:child_process';
import { isAbsolute, join } from 'node:path';

const statuses = new Set(['push','pull','unchanged','conflict','missing_conflict','changed_during_sync','busy','sync_failed']);

function tick(python, script, file) {
  return new Promise(resolve => execFile(python, ['-E','-s',script,file],
    { timeout:20000, maxBuffer:1024, env:{PATH:'/usr/bin:/bin',LANG:'en_US.UTF-8'} },
    (error, stdout) => {
      if (error) return resolve('sync_failed');
      try { resolve(JSON.parse(stdout).status); } catch { resolve('sync_failed'); }
    }));
}

export function createCortexSchedule(config, {run=tick, report=()=>{}}={}) {
  return createSchedule(config, config.cortexBindings, 'cortex_tick.py', statuses, run, report);
}

export function createCuratedDeltaSchedule(config, {run=tick, report=()=>{}}={}) {
  return createSchedule(config, config.curatedDeltaBindings, 'curated_delta_tick.py',
    new Set(['initialized','changed','unchanged','sync_failed']), run, report);
}

function createSchedule(config, bindings, script, accepted, run, report) {
  const routes=new Map();
  for (const row of bindings ?? []) {
    const {sessionKey,configFile,trigger='heartbeat'}=row;
    if (typeof sessionKey !== 'string' || !/^agent:[^:\s]+:[^\s]+$/.test(sessionKey)
        || sessionKey.includes('*') || routes.has(sessionKey) || !['cron','heartbeat'].includes(trigger)
        || !isAbsolute(configFile ?? '') || !isAbsolute(config.python ?? '') || !isAbsolute(config.runtimeRoot ?? ''))
      throw Error('Invalid channel cortex schedule binding');
    routes.set(sessionKey,{configFile,trigger,busy:false});
  }
  return async context=>{
    const key=context?.sessionKey;
    const route=routes.get(key);
    if (!route || route.busy || context.trigger!==route.trigger || context.agentId!==key.split(':')[1]) return;
    route.busy=true;
    try {
      let status;
      try { status=await run(config.python,join(config.runtimeRoot,'openclaw',script),route.configFile); }
      catch { status='sync_failed'; }
      report(accepted.has(status) ? status : 'sync_failed');
    } finally { route.busy=false; }
  };
}
