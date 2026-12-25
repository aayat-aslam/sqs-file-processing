import { useState } from "react";
import { CloudUpload, RefreshCw } from "lucide-react";
import FileUpload from "./components/FileUpload";
import FileList from "./components/FileList";
import StatsCards from "./components/StatsCards";
import Toasts from "./components/Toasts";
import useFiles from "./hooks/useFiles";
import useToasts from "./hooks/useToasts";

export default function App() {
    const { files, statusCounts, total, loading, error, lastUpdated, refresh, removeFile } = useFiles();
    const { toasts, notify, dismiss } = useToasts();
    const [refreshing, setRefreshing] = useState(false);

    const handleRefresh = async () => {
        setRefreshing(true);
        await refresh();
        setRefreshing(false);
    };

    return (
        <div className="app">
            <header className="topbar">
                <div className="topbar-inner">
                    <div className="brand">
                        <div className="brand-mark">
                            <CloudUpload size={22} />
                        </div>
                        <div>
                            <h1>File Processing</h1>
                            <p>Uploads stored in S3 · processed through the queue</p>
                        </div>
                    </div>

                    <div className="topbar-actions">
                        <span className={`live-indicator${error ? " is-offline" : ""}`}>
                            <span className="live-dot" />
                            {error
                                ? "Offline"
                                : lastUpdated
                                    ? `Updated ${lastUpdated.toLocaleTimeString()}`
                                    : "Connecting…"}
                        </span>

                        <button
                            className="button button-secondary"
                            onClick={handleRefresh}
                            disabled={refreshing}
                        >
                            <RefreshCw size={16} className={refreshing ? "spin" : undefined} />
                            Refresh
                        </button>
                    </div>
                </div>
            </header>

            <main className="dashboard">
                <StatsCards total={total} statusCounts={statusCounts} />

                <div className="dashboard-grid">
                    <FileUpload onUploaded={refresh} notify={notify} />

                    <FileList
                        files={files}
                        loading={loading}
                        error={error}
                        total={total}
                        onChanged={refresh}
                        onRemoved={removeFile}
                        notify={notify}
                    />
                </div>
            </main>

            <Toasts toasts={toasts} onDismiss={dismiss} />
        </div>
    );
}
