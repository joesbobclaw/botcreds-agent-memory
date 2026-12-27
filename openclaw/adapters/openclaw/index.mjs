import { createCortexSchedule, createCuratedDeltaSchedule } from './cortex_schedule.mjs';
import { definePluginEntry } from 'openclaw/plugin-sdk/plugin-entry';
import { createRecallFactory, createCuratedFactory, createCuratedWriteFactory, createExtractFactory, createSummaryFactory } from './recall.mjs';
import { createHeartbeatObserver } from './heartbeat.mjs';
import { createObserver, lifecycleHooks } from './observer.mjs';


export default definePluginEntry({
  id: 'botcreds-context-sync', name: 'Agent Memory Context Sync',
  description: 'Observe exact-scope channel text into a private durable local outbox.',
  register(api) {
    const config = api.pluginConfig ?? {};
    api.registerTool(createRecallFactory(config), {
      names: ['search_project_history','read_archived_exchange','list_recent_sessions','project_archive_status'].map(n => 'agent_memory_'+n),
      optional: true,
    });
    api.registerTool(createCuratedFactory(config), {
      names: ['agent_memory_curated_search', 'agent_memory_curated_get'], optional: true,
    });
    api.registerTool(createCuratedWriteFactory(config), {
      names: ['agent_memory_curated_set', 'agent_memory_curated_link'], optional: true,
    });
    api.registerTool(createExtractFactory(config), { names: ['agent_memory_extract_preview', 'agent_memory_draft_session_summary'], optional: true });
    api.registerTool(createSummaryFactory(config), { names: ['agent_memory_save_session_summary'], optional: true });
    if (config.heartbeatBindings?.length) {
      const heartbeat = createHeartbeatObserver(config, { warn: message => api.logger.warn(message) });
      api.on('agent_end', (_event, context) => heartbeat(context));
    }
    if (config.cortexBindings?.length) {
      const observeCortex = createCortexSchedule(config, { report: status => api.logger.info('Agent Memory cortex: ' + status) });
      api.on('agent_end', (_event, context) => observeCortex(context));
    }
    if (config.curatedDeltaBindings?.length) {
      const observeDelta = createCuratedDeltaSchedule(config, { report: status => api.logger.info('Agent Memory curated delta: ' + status) });
      api.on('agent_end', (_event, context) => observeDelta(context));
    }
    if (!config.captureScript && !config.captureConfig) return;
    const observe = createObserver(api.pluginConfig, { warn: message => api.logger.warn(message) });
    api.on('message_received', (event, context) => observe('message_received', event, context));
    for (const hook of lifecycleHooks) api.on(hook, (event, context) => observe(hook, event, context));
    api.on('message_sent', (event, context) => observe('message_sent', event, context));
  },
});
