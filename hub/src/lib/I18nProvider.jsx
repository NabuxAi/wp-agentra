// The panel is Persian-only (see i18n.js), so there is no language to switch.
// The provider stays so `useI18n()` callers keep working and read 'fa'.
import { createContext, useContext } from 'react'
import { getLang } from './i18n.js'

const I18nCtx = createContext({ lang: 'fa' })

export function I18nProvider({ children }) {
  return <I18nCtx.Provider value={{ lang: getLang() }}>{children}</I18nCtx.Provider>
}

// eslint-disable-next-line react-refresh/only-export-components
export const useI18n = () => useContext(I18nCtx)
