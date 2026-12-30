import { httpError } from './i18n.js'

const PATH = /^(plugins|themes|mu-plugins)(\/[A-Za-z0-9_-][A-Za-z0-9_.-]*)+$/

export function validEditPath(path) {
  return typeof path === 'string' && path.length <= 512 && PATH.test(path) && !/[\r\n]/.test(path)
}

// The connector uses WordPress admin privileges for these GETs, including
// private posts and drafts. Keep them restricted to site managers.
export const CONTENT_READS = Object.freeze(['get_pages', 'list_pages', 'get_posts', 'list_posts'])

export const TOOL_INPUT_GUIDE = 'Use list_pages or list_posts for searches and lists, and get_pages or get_posts with a positive id for one item. For edit_file and edit_file_with_backup, read_file first, then pass path, the exact non-empty search text and a string replace. An empty replace removes the match.'

// Run before any proposal, grant or relay. Only the read operation may
// change. Never infer missing edit text, trim code or coerce replace_all.
export function checkedTool(name, args) {
  if (typeof name !== 'string' || !name.trim()) throw httpError(400, 'sites.actionRequired')
  if (!args || typeof args !== 'object' || Array.isArray(args)) throw httpError(400, 'sites.toolArguments')
  if (name === 'get_pages' || name === 'get_posts') {
    // Older connectors require separate list tools. Keep all list filters.
    if (!Object.hasOwn(args, 'id')) return name === 'get_pages' ? 'list_pages' : 'list_posts'
    const id = typeof args.id === 'string' && /^[1-9][0-9]*$/.test(args.id) ? Number(args.id) : args.id
    if (!Number.isSafeInteger(id) || id < 1) throw httpError(400, 'sites.contentId')
  }
  if (name === 'edit_file' || name === 'edit_file_with_backup') {
    if (typeof args.path !== 'string' || !args.path.trim() ||
        (name === 'edit_file_with_backup' && (!validEditPath(args.path) || args.theme))) {
      throw httpError(400, 'sites.editPath')
    }
    if (typeof args.search !== 'string' || !args.search.length || typeof args.replace !== 'string' ||
        (Object.hasOwn(args, 'replace_all') && typeof args.replace_all !== 'boolean')) {
      throw httpError(400, 'sites.editText')
    }
  }
  return name
}
