import { createContext, useCallback, useContext, useEffect, useRef, useState, type ReactNode } from 'react'
import { Icon } from './Icon'

type ToastContextValue = (message: string) => void

const ToastContext = createContext<ToastContextValue>(() => {})

export function useToast(): ToastContextValue {
  return useContext(ToastContext)
}

/** Lightweight status toast positioned above the bottom dock. */
export function ToastProvider({ children }: { children: ReactNode }) {
  const [message, setMessage] = useState('')
  const timer = useRef<number | undefined>(undefined)

  const show = useCallback((next: string) => {
    setMessage(next)
    if (timer.current !== undefined) window.clearTimeout(timer.current)
    timer.current = window.setTimeout(() => setMessage(''), 3200)
  }, [])

  useEffect(() => () => {
    if (timer.current !== undefined) window.clearTimeout(timer.current)
  }, [])

  return (
    <ToastContext.Provider value={show}>
      {children}
      {message && (
        <div className="cj-toast" role="status" aria-live="polite">
          <Icon name="check" />
          <span>{message}</span>
        </div>
      )}
    </ToastContext.Provider>
  )
}
