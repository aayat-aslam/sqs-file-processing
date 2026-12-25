
import { Clock, LoaderCircle, CheckCircle, XCircle } from "lucide-react";

const statuses = {
    pending: {
        label: "Pending",
        className: "pending",
        icon: Clock,
    },
    processing: {
        label: "Processing",
        className: "processing",
        icon: LoaderCircle,
    },
    completed: {
        label: "Completed",
        className: "completed",
        icon: CheckCircle,
    },
    failed: {
        label: "Failed",
        className: "failed",
        icon: XCircle,
    },
};

export default function StatusBadge({ status }) {
    const item = statuses[status] || statuses.pending;
    const Icon = item.icon;

    return (
        <span className={`status-badge ${item.className}`}>
            <Icon size={14} className={status === "processing" ? "spin" : undefined} />
            {item.label}
        </span>
    );
}
