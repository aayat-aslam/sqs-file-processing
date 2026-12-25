import { CheckCircle2, AlertCircle, X } from "lucide-react";

export default function Toasts({ toasts, onDismiss }) {
    return (
        <div className="toasts" aria-live="polite">
            {toasts.map((toast) => {
                const Icon = toast.type === "error" ? AlertCircle : CheckCircle2;

                return (
                    <div className={`toast toast-${toast.type}`} key={toast.id} role="status">
                        <Icon size={18} />
                        <span>{toast.message}</span>
                        <button
                            className="icon-button"
                            onClick={() => onDismiss(toast.id)}
                            aria-label="Dismiss"
                        >
                            <X size={16} />
                        </button>
                    </div>
                );
            })}
        </div>
    );
}
