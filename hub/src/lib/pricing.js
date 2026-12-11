// The price rule the server charges (server/src/payments.store.js priceFor):
// a year is ten months, as the price page promises; 1, 3 and 6 months carry
// no discount. Shown before paying; the invoice the server returns is final.
export const MONTH_CHOICES = [1, 3, 6, 12]
export const priceFor = (monthly, months) => (months === 12 ? monthly * 10 : monthly * months)

// The price page and the account billing page use the same entitlement rule.
// A paid period can expire, but its status remains active until renewed.
// It must never fall back to the trial endpoint.
export function canRequestPilot(subscription) {
  return subscription?.status === 'trialing' &&
    subscription.isTrialing === false &&
    !subscription.pilotRequested && !subscription.isPaid && !subscription.paidExpired
}

export function planAction({ subscription, signedIn, paymentConfigured, planId }) {
  const current = subscription?.plan?.id === planId
  if (paymentConfigured) return current && subscription?.status === 'active' ? 'renew' : 'buy'
  if (!signedIn) return 'signIn'
  if (canRequestPilot(subscription)) return 'pilot'
  if (current) return 'manage'
  return 'unavailable'
}

/** Invoice status → badge colour, shared by the invoice page and the billing list. */
export const INVOICE_BADGE = { paid: 'success', pending: 'warning', failed: 'danger' }
