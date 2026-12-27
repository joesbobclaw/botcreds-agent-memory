import { execFile } from 'node:child_process';
import { isAbsolute, join } from 'node:path';
const states = new Set([
  'healthy','queued','starting','stopped','not_enrolled','retired','paused','source_error',
  'source_record_pending','offline_or_unverified','conflict','stale_or_clock_changed',
  'worker_not_running','worker_process_unverified','worker_error','health_unavailable',
]);

function read(python, file, probe) {
  return new Promise(resolve => execFile(python, ['-I',probe,file],
    {timeout:1500,maxBuffer:1024,env:{PATH:'/usr/bin:/bin',LANG:'en_US.UTF-8'}},
    (error, stdout) => resolve(error ? 'health_unavailable' : stdout.trim())));
}

export function createHeartbeatObserver(config, { check = read, warn = () => {}, now = Date.now } = {}) {
  const routes = new Map();
  for (const binding of config.heartbeatBindings ?? []) {
    const {sessionKey, healthFile, trigger = 'heartbeat'} = binding;
    if (typeof sessionKey !== 'string' || !/^agent:[^:\s]+:[^\s]+$/.test(sessionKey)
        || !['heartbeat','cron'].includes(trigger) || sessionKey.includes('*') || routes.has(sessionKey) || !isAbsolute(healthFile ?? '')
        || !isAbsolute(config.python ?? '') || !isAbsolute(config.runtimeRoot ?? '')) throw Error('Invalid Agent Memory heartbeat binding');
    routes.set(sessionKey,{file:healthFile,trigger,busy:false,lastWarning:-Infinity});
  }
  return async function onHeartbeat(context) {
    if (!context || !['heartbeat','cron'].includes(context.trigger)) return;
    const route = routes.get(context.sessionKey);
    if (!route || context.trigger !== route.trigger || context.agentId !== context.sessionKey.split(':')[1] || route.busy
        || now() - route.lastWarning < 300000) return;
    route.busy = true;
    try {
      let state;
      try { state = await check(config.python, route.file, join(config.runtimeRoot,'openclaw','health.py')); } catch { state = 'health_unavailable'; }
      if (!states.has(state)) state = 'health_unavailable';
      if (!['healthy','queued','starting'].includes(state)) {
        route.lastWarning = now();
        warn('Agent Memory heartbeat: ' + state);
      }
    } finally { route.busy = false; }
  };
}
