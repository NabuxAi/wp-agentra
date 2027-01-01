// ============================================================
// Tool authority — what the assistant may do to a site on its own.
//
// The panel has always had a three-way selector (report / confirm / auto) and
// the server has always stored the answer. Nothing read it. The assistant could
// not act at all, so "how much may it do unattended" was a question about a
// capability that did not exist, and the setting was decoration.
//
// This module is the answer to that question, and the single place it is
// answered. `routes/sites.js` had its own literal list of sensitive tools; two
// lists that must agree are one list that will eventually disagree, so the set
// lives here and the route imports it.
//
// The classification is by consequence, not by name:
//
//   READ       cannot change the site. Always permitted, at every level —
//              refusing to *look* is not caution, it is uselessness.
//   MUTATING   changes the site in a way a backup or a click undoes.
//   SENSITIVE  changes the site in a way that can take it down, destroy data,
//              or hand it to someone else. Always needs a human, at every
//              level — `auto` is authority to work unattended, not authority
//              to run `db_query`.
//
// A tool this module does not know is treated as SENSITIVE. New tools arrive
// in the plugin faster than they arrive here, and the failure that matters is
// the one where an unclassified tool runs unattended.
// ============================================================
import { t } from './i18n.js'
import { CONTENT_READS } from './tool-input.js'

/** Tools that only observe. Safe to run at any authority level. */
export const READ_TOOLS = Object.freeze([
  'site_info',
  'update_status',
  'update_health_check',
  'update_journal_get',
  'backup_list',
  'backup_preflight',
  'backup_read',
  'backup_policy_get',
  'list_plugins',
  'list_themes',
  'list_files',
  'read_file',
  ...CONTENT_READS,
  'list_revisions',
  'list_post_types',
  'list_taxonomies',
  'list_block_types',
  'list_elementor_widgets',
  'list_statuses',
  'count_posts',
  'count_terms',
  'get_option',
  'get_meta',
  'get_settings',
  'search',
  'security_scan',
  'core_integrity',
  'conflict_scan',
  'job_status',
  'preview_url',
  'page_cache_status',
  'render_page',
  'render_blocks',
  'screenshot',
  'rescue_inventory',
  'rescue_leftovers',
  'rescue_db_audit',
  'rescue_verify',
  'list_recipes',
  'get_recipe',
  'list_wp_skills',
  'get_wp_skill',
])

/** Tools that change the site, recoverably. */
export const MUTATING_TOOLS = Object.freeze([
  'backup_run',
  'backup_policy_set',
  'backup_prune',
  'flush_cache',
  'page_cache_purge',
  'perf_clean_transients',
  'set_plugin_state',
  'set_update_policy',
  'update_option',
  'update_settings',
  'update_meta',
  'delete_meta',
  'install_plugin',
  'install_theme',
  'request_upload',
  'write_file',
  'create_block_page',
  'elementor_page_create',
  'restore_revision',
  'upload_media_from_url',
  'job_start',
  'conflict_hunt',
  'wp_rest',
])

/**
 * Tools that need a human every time.
 *
 * `edit_file` and `write_file` look similar and are not: writing a new file is
 * recoverable, editing one in place is how a live theme stops rendering.
 * `activate_theme` is here for the same reason — it is one call away from a
 * white screen on the front page.
 */
export const SENSITIVE_TOOLS = Object.freeze([
  'delete_plugin',
  'delete_theme',
  'activate_theme',
  'edit_file',
  'edit_file_with_backup',
  'restore_file_edit',
  'delete_file',
  'db_query',
  'rescue_rotate_keys',
  'create_plugin',
  // Puts a pre-update snapshot back over the item's live files. The automatic
  // rollback inside the update pipeline is one half of a just-failed wave;
  // this tool is a human deciding, possibly a day later, that a "successful"
  // update is what broke the site — and it overwrites everything that
  // changed since. Same approval as file editing, for the same reason.
  'update_rollback',
  // `append_blocks` and `elementor_section_append` edit a page that is already
  // live: the content visitors see changes the moment they run. Revisions keep
  // the history, but restoring one is a second edit of the same live page, so
  // the policy is `edit_file`'s — a human decides, every time, at every level.
  'append_blocks',
  'elementor_section_append',
  // Writes a drop-in that runs before WordPress and WP_CACHE in wp-config.php.
  // It checks the front page and undoes itself, but a person decides.
  'page_cache_set',
])

const READ = new Set(READ_TOOLS)
const MUTATING = new Set(MUTATING_TOOLS)
const SENSITIVE = new Set(SENSITIVE_TOOLS)

/** Kept as a Set for the route that already thought in these terms. */
export const SENSITIVE_SET = SENSITIVE

export const AUTHORITY_LEVELS = Object.freeze(['report', 'confirm', 'auto', 'yolo'])

// Owner opt-in for explicit, documented site operations only. Unknown tools
// still fail closed. The ordinary three modes retain their existing policy.
const CONTENT_RESOURCES = ['posts', 'pages', 'media', 'categories', 'tags', 'blocks', 'templates', 'menus', 'menu_items', 'comments']
const YOLO_CONTENT = CONTENT_RESOURCES.flatMap(r => ['list', 'get', 'create', 'update', 'delete'].filter(op => !(r === 'media' && op === 'create')).map(op => op + '_' + r))
export function isYoloTool(tool, args = null) {
  const name = String(tool || '')
  if (name === 'job_start' && args?.type && !JOB_TYPES.has(String(args.type))) return false
  return READ.has(name) || MUTATING.has(name) || SENSITIVE.has(name) || YOLO_CONTENT.includes(name)
}

/**
 * Job types that are sensitive whatever the tool that starts them is called.
 *
 * `job_start` is one tool covering seven different jobs. Most are read-only or
 * recoverable — a scan, an integrity check, a backup — which is why the tool as
 * a whole sits under MUTATING. Two are not:
 *
 *   update_apply     installs plugin, theme and core updates. "The update broke
 *                    the site" is the oldest failure in WordPress.
 *   backup_restore   writes a database over the live one. Whatever was there
 *                    between the snapshot and now is gone.
 *
 * Both match this module's own definition of sensitive, so classification has
 * to look at the job type and not stop at the tool name. It did stop there
 * while those two were unreachable from the tool schema; they are reachable
 * now, and under `auto` authority a name-only check would let the assistant
 * restore a backup over a live database without anyone being asked.
 */
export const SENSITIVE_JOB_TYPES = Object.freeze(['update_apply', 'backup_restore'])

/**
 * Every job type this server knows about, mirroring cb_job_types() in the
 * plugin. Kept so an unfamiliar type can be spotted rather than waved through:
 * a site running a newer plugin may offer a job this build has never heard of,
 * and "unknown" is not the same as "safe".
 */
export const JOB_TYPES_KNOWN = Object.freeze([
  'backup',
  'core_integrity',
  'security_scan',
  'conflict_hunt',
  'perf',
  ...SENSITIVE_JOB_TYPES,
])

const SENSITIVE_JOBS = new Set(SENSITIVE_JOB_TYPES)
const JOB_TYPES = new Set(JOB_TYPES_KNOWN)

/**
 * Where a tool sits. Anything unrecognised is sensitive, deliberately.
 *
 * `args` is optional and only consulted for tools whose danger depends on it.
 * Callers that do not pass it get the tool's own classification, which is the
 * cautious answer for job_start: mutating still requires confirm authority.
 */
export function classify(tool, args = null) {
  const name = String(tool || '')

  if (name === 'job_start') {
    const type = String(args?.type || '')
    // An unrecognised job type is sensitive for the same reason an unrecognised
    // tool is: a type this build has not heard of may be anything.
    if (type && !JOB_TYPES.has(type)) return 'sensitive'
    if (SENSITIVE_JOBS.has(type)) return 'sensitive'
  }

  if (name === 'create_block_page' || name === 'elementor_page_create') {
    // Creating a draft is recoverable — trash it and it is gone. Publishing
    // is live content the world sees, made by an unattended assistant if
    // this stayed under `auto`. The draft default is a convention, not a
    // guarantee; the status argument is the actual decision, so it is the
    // thing classified here. `publish` therefore asks a human, the way the
    // generated CRUD tools already fail closed for page creation.
    if (String(args?.status || '') === 'publish') return 'sensitive'
  }

  if (READ.has(name)) return 'read'
  if (MUTATING.has(name)) return 'mutating'
  if (SENSITIVE.has(name)) return 'sensitive'
  return 'sensitive'
}

export function isSensitive(tool, args = null) {
  return classify(tool, args) === 'sensitive'
}

/** Normalise whatever is stored; an unknown level is the most cautious one. */
export function readAuthority(raw) {
  const level = String(raw || '')
  return AUTHORITY_LEVELS.includes(level) ? level : 'report'
}

/**
 * May the assistant run this tool by itself at this authority level?
 *
 * Returns `{ allowed, reason }` rather than a bare boolean, because the caller
 * has to tell the user *why* it stopped — "this needs your approval" and "I am
 * only allowed to look right now" are different sentences and lead to
 * different next steps.
 */
export function permits(level, tool, args = null) {
  const authority = readAuthority(level)
  const kind = classify(tool, args)

  if (kind === 'read') {
    return { allowed: true, kind, reason: null, reasonKey: null }
  }
  if (authority === 'yolo' && isYoloTool(tool, args)) {
    return { allowed: true, kind, reason: null, reasonKey: null }
  }
  if (kind === 'sensitive') {
    return refusal(kind, 'authority.reasons.sensitive')
  }
  // Mutating.
  if (authority === 'auto') {
    return { allowed: true, kind, reason: null, reasonKey: null }
  }
  if (authority === 'confirm') {
    return refusal(kind, 'authority.reasons.needsApproval')
  }
  return refusal(kind, 'authority.reasons.reportOnly')
}

/**
 * A refusal carries its reason twice: `reason` in English (what gets stored,
 * e.g. in proposals.reason, and what logs read) and `reasonKey`, so whoever
 * shows it to a person renders it in that person's language.
 */
const refusal = (kind, reasonKey) => ({ allowed: false, kind, reason: t('en', reasonKey), reasonKey })

// The stored reasons this module has ever produced, in every language they
// were written in — rows from before translation hold the Persian text.
const LEGACY_REASONS = {
  'این اقدام حساس است و در هر سطحی به تأیید صریح شما نیاز دارد.': 'authority.reasons.sensitive',
  'این تغییر به تأیید شما نیاز دارد.': 'authority.reasons.needsApproval',
  'سطح اختیار روی «فقط گزارش» است، پس تغییری روی سایت انجام نمی‌دهم.': 'authority.reasons.reportOnly',
}

/**
 * A stored refusal reason, in `locale`. Recognises the English and the
 * pre-translation Persian wording of every reason permits() produces; any
 * other text (a reason written by someone else) is returned unchanged.
 */
export function localizeReason(locale, reason) {
  if (!reason) return reason
  const key = LEGACY_REASONS[reason] ||
    ['sensitive', 'needsApproval', 'reportOnly']
      .map((k) => `authority.reasons.${k}`)
      .find((k) => t('en', k) === reason)
  return key ? t(locale, key) : reason
}

/** The tools the model is offered at a given level: everything it may see. */
export function offeredTools(level) {
  const authority = readAuthority(level)
  if (authority === 'yolo') return [...new Set([...READ_TOOLS, ...MUTATING_TOOLS, ...SENSITIVE_TOOLS, ...YOLO_CONTENT])]
  if (authority === 'auto') return [...READ_TOOLS, ...MUTATING_TOOLS]
  // At `report` and `confirm` the model is still shown the mutating tools, so
  // it can *propose* one precisely instead of describing it in prose. Whether
  // the call runs is decided by `permits`, not by what it was offered.
  return [...READ_TOOLS, ...MUTATING_TOOLS]
}
