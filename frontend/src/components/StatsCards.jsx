import { Files, Loader, CheckCircle2, XCircle } from "lucide-react";

export default function StatsCards({ total, statusCounts }) {
    const counts = statusCounts ?? {};

    const cards = [
        { label: "Total files", value: total, icon: Files, tone: "neutral" },
        {
            label: "In progress",
            value: (counts.pending ?? 0) + (counts.processing ?? 0),
            icon: Loader,
            tone: "info",
        },
        { label: "Completed", value: counts.completed ?? 0, icon: CheckCircle2, tone: "success" },
        { label: "Failed", value: counts.failed ?? 0, icon: XCircle, tone: "danger" },
    ];

    return (
        <section className="stats" aria-label="File statistics">
            {cards.map(({ label, value, icon: Icon, tone }) => (
                <div className={`stat-card stat-${tone}`} key={label}>
                    <div className="stat-icon">
                        <Icon size={20} />
                    </div>
                    <div>
                        <p className="stat-label">{label}</p>
                        <p className="stat-value">{value}</p>
                    </div>
                </div>
            ))}
        </section>
    );
}
