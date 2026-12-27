/** Observation only: no transcript reads, tool capture, network, or reply changes. */
import { spawn } from 'node:child_process';
import { isAbsolute } from 'node:path';

export const lifecycleHooks = ['session_start', 'session_end', 'before_compaction', 'after_compaction'];

export function createObserver(config, { launch = spawn, warn = () => {} } = {}) {
  if (!config || !['python', 'captureScript', 'captureConfig'].every(k => typeof config[k] === 'string' && isAbsolute(config[k]))) {
    throw new Error('Agent Memory requires explicit absolute controller/config paths');
  }
  return async function observe(hook, event, context) {
    const lifecycle = lifecycleHooks.includes(hook);
    if (!lifecycle && !['message_received', 'message_sent'].includes(hook)) throw new Error('Unsupported observation hook');
    if (hook === 'message_sent' && event.success !== true) return;
    const packet = { hook, context: {
      channelId: context.channelId, accountId: context.accountId,
      conversationId: context.conversationId, sessionKey: context.sessionKey,
    }, event: { content: event.content, messageId: event.messageId,
      ...(hook === 'message_sent' ? { success: event.success } : {}) } };
    if (lifecycle) {
      if (typeof context.sessionKey !== 'string' || typeof context.sessionId !== 'string'
          || (event.sessionKey !== undefined && event.sessionKey !== context.sessionKey)
          || (event.sessionId !== undefined && event.sessionId !== context.sessionId)) return;
      packet.context = {sessionKey: context.sessionKey, sessionId: context.sessionId};
      packet.event = {};
    }
    // Do not forward sender contacts, metadata, media, location, quoted history or hidden model state.
    const input = JSON.stringify(packet);
    if (Buffer.byteLength(input) > 262144) { warn('Agent Memory capture input exceeds limit; message not archived'); return; }
    await new Promise(resolve => {
      let settled = false;
      const done = ok => { if (!settled) { settled = true; if (!ok) warn('Agent Memory local capture failed; no cloud acknowledgment'); resolve(); } };
      let child;
      try {
        child = launch(config.python, [config.captureScript, '--config', config.captureConfig, 'hook-openclaw'],
          { stdio: ['pipe', 'ignore', 'ignore'], timeout: 3000, shell: false });
        child.once('error', () => done(false));
        child.once('exit', code => done(code === 0));
        child.stdin.on('error', () => done(false));
        child.stdin.end(input);
      } catch { done(false); }
    });
  };
}

