import { useCallback, useState } from "react";

/**
 * Small notification queue; each toast disappears after a few seconds.
 */
export default function useToasts(durationMs = 4000) {
    const [toasts, setToasts] = useState([]);

    const dismiss = useCallback((id) => {
        setToasts((current) => current.filter((toast) => toast.id !== id));
    }, []);

    const notify = useCallback((message, type = "success") => {
        const id = crypto.randomUUID();

        setToasts((current) => [...current, { id, message, type }]);
        setTimeout(() => dismiss(id), durationMs);
    }, [dismiss, durationMs]);

    return { toasts, notify, dismiss };
}
