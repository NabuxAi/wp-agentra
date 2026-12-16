import { Navigate, useLocation } from 'react-router-dom'
import { useAuth } from './auth.jsx'

export default function ProtectedRoute({ children }) {
  const { user, ready } = useAuth()
  const location = useLocation()

  if (!ready) {
    return <div style={{ minHeight: '100vh', background: 'var(--gd-bg-app)' }} aria-hidden="true" />
  }

  if (!user) {
    return <Navigate to="/login" state={{ returnTo: location.pathname + location.search }} replace />
  }

  return children
}
