// ============================================================
// The assistant — answers built from what the site actually reports.
//
// It used to return one hardcoded paragraph to every question, including
// invented figures ("host storage reached 82%") for a metric this system has
// never measured. That is the most damaging kind of fake data in the product:
// it is phrased as a personal report about *your* site, so it is believed.
//
// What replaces it has one rule — every sentence traces to a real reading, and
// anything not measured is named as not measured. When a language model is
// configured, it is given these same facts and told it may not add any; when
// one is not, the briefing itself is the answer. In neither case does the
// assistant invent a number.
// ============================================================
import * as connector from './connector.js'
import * as events from './events.js'
import { config } from './config.js'
import { updatesFromStatus } from './live.js'
import { classify, offeredTools, permits, readAuthority } from './authority.js'
import * as proposalStore from './proposals.js'
import { checkedTool, TOOL_INPUT_GUIDE } from './tool-input.js'
import { t, normalizeLocale, DEFAULT_LOCALE, errorMessage } from './i18n.js'
import { monitors } from './monitors.store.js'

/**
 * The language a model is told to answer in, by locale code. Named in English
 * because the system prompt is English; a bare "fa" is easy for a model to
 * misread.
 */
const LANGUAGE_NAMES = {
  en: 'English', fa: 'Persian (Farsi)', ar: 'Arabic', de: 'German', es: 'Spanish',
  fr: 'French', tr: 'Turkish', ru: 'Russian', zh: 'Simplified Chinese',
}
export const languageName = (locale) => LANGUAGE_NAMES[normalizeLocale(locale) || DEFAULT_LOCALE]

/**
 * The chat-completions URL for an OpenAI-compatible gateway.
 *
 * ASSISTANT_URL is written by a person, and every OpenAI-compatible base URL
 * in the wild ends in /v1 — the provider docs, the SDK defaults, our own
 * gateway's published address. Appending /v1 unconditionally therefore turns
 * the most natural value anyone could enter into /v1/v1/chat/completions and a
 * 404, which surfaces as "the assistant is not answering" with nothing to say
 * why. Accept the URL with or without it.
 */
export function completionsEndpoint(base) {
  const trimmed = String(base || '').replace(/\/+$/, '')
  const root = trimmed.replace(/\/v1$/, '')
  return `${root}/v1/chat/completions`
}

/**
 * The prose inside whatever the model actually returned.
 *
 * The reply goes straight onto the owner's screen, so anything the model wraps
 * around it is visible. Models asked for structure elsewhere in a conversation
 * will sometimes answer with a JSON object or a fenced block even when the
 * prompt asks for prose — and a reply rendered as {"reply": "The site ..."}
 * is not a degraded answer, it is an unreadable one.
 *
 * Only unwrapping when the payload is an object carrying a known text field
 * keeps a legitimate answer that merely happens to discuss JSON intact.
 */
export function plainReply(content) {
  const text = String(content ?? '').replace(/<think\b[^>]*>[\s\S]*?<\/think\s*>/gi, '').replace(/<think\b[^>]*>[\s\S]*$/gi, '').trim()
  if (!text) return ''

  const fenced = text.match(/^```(?:[ \t]*json(?=\s|\{))?\s*([\s\S]*?)\s*```$/i)
  const inner = fenced ? fenced[1].trim() : text
  if (!inner.startsWith('{')) return fenced ? inner : text

  try {
    const parsed = JSON.parse(inner)
    for (const key of ['reply', 'answer', 'content', 'text', 'message']) {
      if (typeof parsed?.[key] === 'string' && parsed[key].trim()) {
        return parsed[key].replace(/<think\b[^>]*>[\s\S]*?<\/think\s*>/gi, '').replace(/<think\b[^>]*>[\s\S]*$/gi, '').trim()
      }
    }
  } catch {
    // Not JSON after all — a reply that merely opens with a brace.
  }
  return fenced ? inner : text
}

const unwrap = (raw) => {
  const text = raw?.content?.[0]?.text
  if (typeof text === 'string') { try { return JSON.parse(text) } catch { return null } }
  return raw || null
}

/**
 * Everything we can currently say about a site, with its gaps.
 *
 * Each probe is settled independently: one connector call failing must not
 * blank the others, and a failure is itself a fact worth reporting — "I could
 * not reach your site" is a real answer.
 */
export async function gatherFacts(site, locale = DEFAULT_LOCALE) {
  const facts = { known: [], unknown: [] }
  const tr = (key, vars) => t(locale, key, vars)
  const err = (e) => e?.message || tr('assistant.facts.error')

  // Settled like every other probe below. This was the one unguarded call in a
  // function whose whole premise is that a failing source must not blank the
  // rest — a database hiccup turned the entire assistant into a 500 instead of
  // an answer that says which part is missing.
  try {
    const openEvents = (await events.list(site.id, 40)).filter((e) => !e.resolved_at)
    facts.openAlerts = openEvents.map((e) => ({ severity: e.severity, title: e.title, kind: e.kind }))
  } catch (e) {
    facts.openAlerts = []
    facts.unknown.push(tr('assistant.facts.alertsUnread', { error: err(e) }))
  }

  // Uptime comes from the site's own HTTP monitors: plain GETs that need no
  // pairing, so it is read even for a site that is not connected yet. Named
  // explicitly when there is none: an answer that skips the question reads as
  // "everything is fine" instead of "nothing measured it".
  try {
    const uptime = await monitors.siteAvailability(site.id, locale)
    if (uptime.days7.measured || uptime.days30.measured) facts.uptime = uptime
    else facts.unknown.push(tr('assistant.facts.noMonitors'))
  } catch (e) {
    facts.unknown.push(tr('assistant.facts.uptimeUnread', { error: err(e) }))
  }

  if (!site.paired || !site.url || !site.secret) {
    facts.unknown.push(tr('assistant.facts.notConnected'))
    return facts
  }

  const target = { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }
  const [info, updates, backups, preflight] = await Promise.allSettled([
    connector.callTool(target, 'site_info', {}),
    connector.callTool(target, 'update_status', {}),
    connector.callTool(target, 'backup_list', {}),
    connector.callTool(target, 'backup_preflight', {}),
  ])

  if (info.status === 'fulfilled') {
    const d = unwrap(info.value)
    if (d) facts.site = { wp: d.wp_version || null, php: d.php_version || null, title: d.name || null }
  } else {
    facts.unknown.push(tr('assistant.facts.infoUnread', { error: err(info.reason) }))
  }

  if (updates.status === 'fulfilled') {
    const live = updatesFromStatus(unwrap(updates.value), locale)
    if (live) {
      facts.updates = {
        pending: live.queue?.length ?? 0,
        wpVersion: live.wpVersion, wpLatest: live.wpLatest,
        policy: live.policy || null,
        items: (live.queue || []).slice(0, 6).map((q) => `${q.name} → ${q.to}`),
      }
    }
  } else {
    facts.unknown.push(tr('assistant.facts.updatesUnread', { error: err(updates.reason) }))
  }

  if (backups.status === 'fulfilled') {
    const d = unwrap(backups.value)
    if (d && Array.isArray(d.backups)) {
      facts.backups = {
        count: d.backups.length,
        last: d.backups[0] ? new Date(d.backups[0].created_at * 1000).toLocaleString(normalizeLocale(locale) || DEFAULT_LOCALE) : null,
        verified: d.backups[0] ? Boolean(d.backups[0].verified) : null,
      }
    }
  } else {
    facts.unknown.push(tr('assistant.facts.backupsUnread', { error: err(backups.reason) }))
  }

  if (preflight.status === 'fulfilled') {
    const d = unwrap(preflight.value)
    if (d && d.free_disk_formatted) {
      facts.disk = {
        freeFormatted: d.free_disk_formatted,
        totalFull: d.total_full_formatted,
        freeBytes: d.free_disk_bytes,
      }
    }
  }


  return facts
}

/** The briefing, in the reader's language, entirely from `facts`. */
export function renderBriefing(facts, locale = DEFAULT_LOCALE) {
  const lines = []
  const tr = (key, vars) => t(locale, key, vars)

  if (facts.site) {
    const bits = []
    if (facts.site.wp) bits.push(tr('assistant.briefing.wp', { version: facts.site.wp }))
    if (facts.site.php) bits.push(`PHP ${facts.site.php}`)
    if (bits.length) lines.push(tr('assistant.briefing.runsOn', { stack: bits.join(tr('assistant.briefing.and')) }))
  }

  if (facts.disk?.freeFormatted) {
    lines.push(tr('assistant.briefing.disk', { free: facts.disk.freeFormatted, full: facts.disk.totalFull || '—' }))
  }

  if (facts.updates) {
    if (facts.updates.pending > 0) {
      lines.push(facts.updates.items.length
        ? tr('assistant.briefing.pendingWithItems', { count: facts.updates.pending, items: facts.updates.items.join(tr('assistant.briefing.listSep')) })
        : tr('assistant.briefing.pending', { count: facts.updates.pending }))
    } else {
      lines.push(tr('assistant.briefing.upToDate'))
    }
    if (facts.updates.wpVersion && facts.updates.wpLatest && facts.updates.wpVersion !== facts.updates.wpLatest) {
      lines.push(tr('assistant.briefing.coreBehind', { current: facts.updates.wpVersion, latest: facts.updates.wpLatest }))
    }
  }

  if (facts.openAlerts?.length) {
    const crit = facts.openAlerts.filter((a) => a.severity === 'critical')
    lines.push(
      crit.length
        ? tr('assistant.briefing.criticalAlerts', { count: crit.length, titles: crit.slice(0, 3).map((a) => a.title).join(tr('assistant.briefing.titleSep')) })
        : tr('assistant.briefing.openAlerts', { count: facts.openAlerts.length })
    )
  } else {
    lines.push(tr('assistant.briefing.noAlerts'))
  }

  if (facts.backups) {
    lines.push(
      facts.backups.count
        ? tr(facts.backups.verified ? 'assistant.briefing.lastBackupVerified' : 'assistant.briefing.lastBackupUnverified', { when: facts.backups.last })
        : tr('assistant.briefing.noBackups')
    )
  }

  if (facts.uptime) {
    const w = facts.uptime.days7.measured ? { days: 7, ...facts.uptime.days7 } : { days: 30, ...facts.uptime.days30 }
    lines.push(tr('assistant.briefing.uptime', { days: w.days, percent: w.percent, incidents: w.incidents, scope: facts.uptime.scope }))
  }

  if (!lines.length) lines.push(tr('assistant.briefing.noData'))

  return lines.join(' ')
}

// How many times the model may ask for a tool before we stop. A maintenance
// question needs two or three calls; anything past that is a loop, and a loop
// against a live site is worse than an incomplete answer.
//
// Five suits "is my site up to date?". It does not suit "work out why the
// checkout is broken", which legitimately reads several things before it can
// say anything — and silently truncating that produces a confident, incomplete
// answer, which is the worst outcome available.
const DEFAULT_TOOL_STEPS = 5

// The ceiling a caller may ask for. A budget is a bound on how much a single
// question may do to a live site; one the caller can set to anything is not a
// bound at all. ASSISTANT_MAX_TOOL_STEPS moves it for a deployment that wants
// longer investigations, without letting any individual request decide.
const HARD_TOOL_STEP_LIMIT = (() => {
  const raw = process.env.ASSISTANT_MAX_TOOL_STEPS?.trim()
  if (!raw) return 12
  const parsed = Number(raw)
  return Number.isInteger(parsed) && parsed > 0 ? parsed : 12
})()

/**
 * The step budget for one question.
 *
 * Anything unusable — absent, not a number, zero, negative, fractional — falls
 * back to the default rather than being clamped into something surprising. A
 * caller asking for 0 steps means an assistant that can only guess, which is
 * never what anyone wants and is more likely a bug in the caller.
 */
export function stepBudget(requested) {
  // Only a number or a numeric string. Number(true) is 1, which would quietly
  // turn `maxToolSteps: true` — a plausible thing for a caller to send — into a
  // one-step budget rather than the default.
  if (typeof requested !== 'number' && typeof requested !== 'string') {
    return DEFAULT_TOOL_STEPS
  }
  const n = Number(requested)
  if (!Number.isInteger(n) || n < 1) return DEFAULT_TOOL_STEPS
  return Math.min(n, HARD_TOOL_STEP_LIMIT)
}

/** The tool list handed to the model, as OpenAI-wire function definitions. */
function toolSchemas(level) {
  return offeredTools(level).map((name) => ({
    type: 'function',
    function: {
      name,
      description: `WP Claude Bridge tool \`${name}\` on the managed site.`,
      // The plugin validates its own arguments and is the authority on their
      // shape. Re-declaring 58 schemas here would be a second source of truth
      // that drifts; an open object lets the model pass what the tool wants and
      // lets the plugin reject what it does not.
      parameters: { type: 'object', properties: {}, additionalProperties: true },
    },
  }))
}

/**
 * Run one tool the model asked for, or refuse it.
 *
 * A refusal is returned to the model as the tool's result rather than thrown:
 * "you may not do that without approval" is information it needs in order to
 * say something useful, and hiding it produces an assistant that silently does
 * nothing.
 */
async function runToolCall(site, level, call, proposals, locale) {
  let name = call?.function?.name || ''
  let args = {}
  try {
    args = call?.function?.arguments ? JSON.parse(call.function.arguments) : {}
  } catch {
    return { ok: false, error: 'arguments were not valid JSON' }
  }

  try {
    name = checkedTool(name, args)
  } catch (error) {
    return { ok: false, error: errorMessage(locale, error) }
  }

  // Args matter to the verdict: job_start covers seven jobs and two of them
  // (update_apply, backup_restore) are sensitive whatever the tool is called.
  const verdict = permits(level, name, args)
  // The model reads the refusal reason in the user's language; the stored
  // proposal keeps the English reason (proposals.reason is rendered per viewer
  // by authority.localizeReason on the way out).
  if (!verdict.allowed) {
    const reason = t(locale, verdict.reasonKey)
    const pending = await proposalStore
      .record({
        siteId: site.id,
        userId: site.user_id,
        tool: name,
        args,
        kind: verdict.kind,
        reason: verdict.reason,
        authority: level,
      })
      .catch(() => null)

    proposals.push({ id: pending?.id, tool: name, args, kind: verdict.kind, reason, reasonKey: verdict.reasonKey })

    return { ok: false, refused: true, reason }
  }

  if (!site.paired || !site.url || !site.secret) {
    return { ok: false, error: 'site is not connected' }
  }

  try {
    const result = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      name,
      args,
    )
    if (result?.isError) {
      return { ok: false, error: result.content?.find(item => item.type === 'text')?.text || t(locale, 'sites.actionFailed') }
    }
    // Anything that changed the site is logged, whether a human asked for it or
    // the assistant did it under standing authority. "Nobody remembers doing
    // that" is exactly what an audit trail is for.
    if (verdict.kind !== 'read') {
      events.record({
        siteId: site.id,
        kind: 'action',
        severity: 'info',
        title: t('en', 'assistant.events.ran', { tool: name }),
        detail: { op: name, args, by: 'assistant', authority: level, i18n: { key: 'assistant.events.ran', vars: { tool: name } } },
      }).catch(() => {})
    }
    return { ok: true, result: unwrap(result) ?? result }
  } catch (e) {
    return { ok: false, error: e.message || 'tool failed' }
  }
}

/**
 * Answer a question.
 *
 * With no model configured this returns the briefing plus an honest note that
 * it cannot hold a conversation — better than a fluent paragraph that happens
 * to be fiction. With a model, the facts go in as the only permitted source,
 * and the model may additionally reach for the site's own tools — bounded by
 * the authority level the owner chose, which until now nothing consulted.
 */
export async function answer(site, message, { maxToolSteps, locale = DEFAULT_LOCALE } = {}) {
  const tr = (key, vars) => t(locale, key, vars)
  const facts = await gatherFacts(site, locale)
  const briefing = renderBriefing(facts, locale)
  const refs = []
  if (facts.updates) refs.push(tr('assistant.refs.updates'))
  if (facts.openAlerts?.length) refs.push(tr('assistant.refs.alerts'))
  if (facts.backups) refs.push(tr('assistant.refs.backups'))
  const toolRef = (r) => tr('assistant.refs.tool', { tool: r })

  if (!config.assistant?.url || !config.assistant?.key) {
    return {
      reply: briefing,
      refs,
      grounded: true,
      note: tr('assistant.notes.noModel'),
      unknown: facts.unknown,
    }
  }

  const system = [
    `You are a WordPress maintenance assistant. Always reply in ${languageName(locale)}, the language of the site owner you are talking to.`,
    'You may ONLY use the facts given below. If the answer is not in them, say plainly that it is not measured.',
    'Never invent a number, a date, a version, a percentage, or a file name.',
    'Be brief and concrete.',
    '',
    'FACTS:',
    briefing,
    '',
    'NOT MEASURED (say so if asked about these):',
    ...facts.unknown.map((u) => `- ${u}`),
    '',
    // The model has to know the shape of its own permission, or it will either
    // promise actions it cannot take or refuse ones it can.
    'TOOLS: you may call the site\'s tools to check something rather than guess.',
    TOOL_INPUT_GUIDE,
    `AUTHORITY: ${readAuthority(site.authority)}.`,
    '- report:  you may read anything. Changes are never performed, only proposed.',
    '- confirm: you may read anything. A change is proposed for the owner to approve, not performed.',
    '- auto:    you may read and perform recoverable changes yourself.',
    '- yolo: the owner has authorized known site operations without per-action approval. Unknown tools remain guarded. Only execute the task the user asked for.',
    'Destructive tools require approval in the other modes; YOLO is not permission to perform unrelated changes.',
    '',
    // The server, not the model, decides what may run. So the model must CALL
    // the tool it wants — a refusal comes back as the tool's result and is
    // recorded as a proposal carrying the real arguments, which is what puts an
    // approve button in front of the owner. A model that instead describes the
    // change in prose produces no proposal at all: the owner reads a paragraph,
    // has nothing to approve, and has to go and do it by hand. Asking for the
    // tool is therefore always correct, whatever the authority level.
    'ALWAYS call the tool for the change you intend, even when you expect it to',
    'be refused. Do not describe a change instead of requesting it: the refusal',
    'is what creates the approval the owner clicks. The server enforces the',
    'authority above — you do not need to enforce it yourself.',
    'If a tool comes back refused, say what you would do and that it needs their approval. Do not pretend it ran.',
    '',
    `Reply with plain ${languageName(locale)} prose. Do not wrap your answer in JSON or code fences.`,
  ].join('\n')

  const level = readAuthority(site.authority)
  const budget = stepBudget(maxToolSteps)
  const messages = [
    { role: 'system', content: system },
    { role: 'user', content: String(message || '') },
  ]
  const proposals = []
  const ran = []

  // Retry only inference, before any returned tool call is executed.
  // Preserve the exact conversation and tool outcomes across providers.
  const models = [...new Set([config.assistant.model,
    ...String(process.env.ASSISTANT_FALLBACK_MODELS || 'nabu-cheap').split(',').map(s => s.trim()).filter(Boolean)])].slice(0, 2)
  let activeModel = models[0]
  const post = async (payload) => {
    let lastError
    const attempts = [activeModel, ...models.filter(m => m !== activeModel)]
    for (const model of attempts) {
      try {
        const res = await fetch(completionsEndpoint(config.assistant.url), {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            Authorization: `Bearer ${config.assistant.key}`,
          },
          body: JSON.stringify({ ...payload, model, max_tokens: 1024 }),
          signal: AbortSignal.timeout(20000),
        })
        if (!res.ok) {
          const error = new Error(`HTTP ${res.status}`)
          error.retryable = [401, 403, 408, 429].includes(res.status) || res.status >= 500
          throw error
        }
        const body = await res.json()
        const choice = body?.choices?.[0]?.message
        if (!choice || (!plainReply(choice.content) && !choice.tool_calls?.length) || (body?.choices?.[0]?.finish_reason === 'length' && !choice.tool_calls?.length)) {
          throw new Error('empty model reply')
        }
        activeModel = model
        return body
      } catch (e) {
        lastError = e
        if (e.retryable === false) throw e
        console.warn('[assistant] inference failed', model, String(e.message).slice(0, 100))
      }
    }
    throw lastError
  }

  try {
    const tools = site.paired ? toolSchemas(level) : []

    for (let step = 0; ; step++) {
      const body = await post({
        model: config.assistant.model,
        messages,
        temperature: 0.2,
        ...(tools.length ? { tools, tool_choice: 'auto' } : {}),
      })

      const choice = body?.choices?.[0]?.message
      const calls = choice?.tool_calls || []

      if (!calls.length) {
        const reply = plainReply(choice?.content)
        if (!reply) throw new Error('empty reply')
        return {
          reply,
          refs: [...refs, ...ran.map(toolRef)],
          grounded: true,
          unknown: facts.unknown,
          authority: level,
          ...(ran.length ? { ran } : {}),
          ...(proposals.length ? { proposals, requiresApproval: true } : {}),
        }
      }

      // The model wants to act, but the step budget is gone. Asking it again
      // with the tools still attached is not a stop — a model that requests a
      // tool every turn would keep requesting one forever. Take the tools away
      // and make one final call, so the turn ends with an answer built from
      // what has already been gathered.
      if (step >= budget) {
        messages.push({
          role: 'user',
          content: `Enough tools have run. Answer now using only what you already have, in ${languageName(locale)}.`,
        })
        const last = await post({ model: config.assistant.model, messages, temperature: 0.2 })
        const reply = plainReply(last?.choices?.[0]?.message?.content) || briefing
        return {
          reply,
          refs: [...refs, ...ran.map(toolRef)],
          grounded: true,
          unknown: facts.unknown,
          authority: level,
          truncated: true,
          ...(ran.length ? { ran } : {}),
          ...(proposals.length ? { proposals, requiresApproval: true } : {}),
        }
      }

      messages.push(choice)
      for (const call of calls) {
        const outcome = await runToolCall(site, level, call, proposals, locale)
        if (outcome.ok) ran.push(call.function.name)
        messages.push({
          role: 'tool',
          tool_call_id: call.id,
          content: JSON.stringify(outcome).slice(0, 8000),
        })
      }
    }
  } catch (e) {
    // Falling back to the briefing beats an error screen: the facts are already
    // gathered, and they answer most questions people actually ask.
    return {
      reply: briefing,
      refs: [...refs, ...ran.map(toolRef)],
      grounded: true,
      note: tr('assistant.notes.modelDown', { error: e.message }),
      unknown: facts.unknown,
      authority: level,
      ...(ran.length ? { ran } : {}),
      ...(proposals.length ? { proposals, requiresApproval: true } : {}),
    }
  }
}
