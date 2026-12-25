import { useMemo, useState } from "react";
import { AlertCircle, Download, Inbox, RotateCcw, Search, Trash2 } from "lucide-react";
import { deleteFile, getFileDownloadUrl, retryFile } from "../api/fileApi";
import { timeAgo } from "../utils/format";
import FileThumbnail from "./FileThumbnail";
import StatusBadge from "./StatusBadge";

const FILTERS = [
    { key: "all", label: "All", matches: () => true },
    {
        key: "active",
        label: "In progress",
        matches: (file) => file.status === "pending" || file.status === "processing",
    },
    { key: "completed", label: "Completed", matches: (file) => file.status === "completed" },
    { key: "failed", label: "Failed", matches: (file) => file.status === "failed" },
];

export default function FileList({ files, loading, error, total, onChanged, onRemoved, notify }) {
    const [filter, setFilter] = useState("all");
    const [query, setQuery] = useState("");
    const [busyUuid, setBusyUuid] = useState(null);

    const visibleFiles = useMemo(() => {
        const activeFilter = FILTERS.find((item) => item.key === filter) ?? FILTERS[0];
        const search = query.trim().toLowerCase();

        return files.filter(
            (file) =>
                activeFilter.matches(file) &&
                (!search || file.original_name.toLowerCase().includes(search))
        );
    }, [files, filter, query]);

    const handleDownload = async (file) => {
        try {
            const response = await getFileDownloadUrl(file.file_uuid);

            // The signed URL is served with Content-Disposition: attachment, so
            // the browser saves the file and this page stays open.
            const link = document.createElement("a");
            link.href = response.data.download_url;
            link.download = response.data.filename ?? "";
            document.body.appendChild(link);
            link.click();
            link.remove();
        } catch {
            notify("Unable to download file.", "error");
        }
    };

    const handleRetry = async (file) => {
        setBusyUuid(file.file_uuid);

        try {
            await retryFile(file.file_uuid);
            notify(`"${file.original_name}" queued for processing again.`);
            onChanged();
        } catch (error) {
            notify(error.response?.data?.message || "Unable to retry processing.", "error");
        } finally {
            setBusyUuid(null);
        }
    };

    const handleDelete = async (file) => {
        const confirmed = window.confirm(
            `Delete "${file.original_name}"? This will permanently remove it from the system and cannot be undone.`
        );

        if (!confirmed) return;

        setBusyUuid(file.file_uuid);

        try {
            await deleteFile(file.file_uuid);
            onRemoved(file.file_uuid);
            notify(`"${file.original_name}" deleted.`);
            onChanged();
        } catch (error) {
            notify(error.response?.data?.message || "Unable to delete file.", "error");
        } finally {
            setBusyUuid(null);
        }
    };

    return (
        <section className="card files-card">
            <div className="card-header card-header-row">
                <div>
                    <h2>Files</h2>
                    <p>
                        {loading
                            ? "Loading…"
                            : `${total === 1 ? "1 file" : `${total} files`}${total > files.length ? ` · showing latest ${files.length}` : ""}`}
                    </p>
                </div>
            </div>

            <div className="toolbar">
                <label className="search">
                    <Search size={16} />
                    <input
                        type="search"
                        placeholder="Search by file name"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                    />
                </label>

                <div className="segmented" role="tablist" aria-label="Filter by status">
                    {FILTERS.map((item) => (
                        <button
                            key={item.key}
                            role="tab"
                            aria-selected={filter === item.key}
                            className={filter === item.key ? "is-active" : undefined}
                            onClick={() => setFilter(item.key)}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>
            </div>

            {error && (
                <div className="banner banner-error" role="alert">
                    <AlertCircle size={18} />
                    {error}
                </div>
            )}

            {loading ? (
                <ul className="file-rows" aria-busy="true">
                    {[0, 1, 2].map((index) => (
                        <li className="file-row skeleton-row" key={index}>
                            <div className="skeleton skeleton-thumb" />
                            <div className="file-info">
                                <div className="skeleton skeleton-line" />
                                <div className="skeleton skeleton-line short" />
                            </div>
                        </li>
                    ))}
                </ul>
            ) : visibleFiles.length === 0 ? (
                <div className="empty-state">
                    <Inbox size={36} />
                    <p className="empty-title">
                        {files.length === 0 ? "No files yet" : "No files match"}
                    </p>
                    <p>
                        {files.length === 0
                            ? "Upload a file to see it here."
                            : "Try a different search or filter."}
                    </p>
                </div>
            ) : (
                <ul className="file-rows">
                    {visibleFiles.map((file) => (
                        <li className="file-row" key={file.file_uuid}>
                            <FileThumbnail file={file} />

                            <div className="file-info">
                                <strong title={file.original_name}>{file.original_name}</strong>

                                <small title={`ID: ${file.file_uuid}`}>
                                    Uploaded {timeAgo(file.created_at)}
                                    {file.attempts > 1 && ` · ${file.attempts} attempts`}
                                </small>

                                {file.status === "failed" && file.error_message && (
                                    <small className="file-error" title={file.error_message}>
                                        {file.error_message}
                                    </small>
                                )}
                            </div>

                            <StatusBadge status={file.status} />

                            <div className="row-actions">
                                {file.status === "completed" && (
                                    <button
                                        className="icon-button"
                                        onClick={() => handleDownload(file)}
                                        title="Download original file"
                                        aria-label={`Download ${file.original_name}`}
                                    >
                                        <Download size={18} />
                                    </button>
                                )}

                                {file.status === "failed" && (
                                    <button
                                        className="icon-button"
                                        onClick={() => handleRetry(file)}
                                        disabled={busyUuid === file.file_uuid}
                                        title="Retry processing"
                                        aria-label={`Retry ${file.original_name}`}
                                    >
                                        <RotateCcw size={18} />
                                    </button>
                                )}

                                {file.status !== "processing" && (
                                    <button
                                        className="icon-button icon-button-danger"
                                        onClick={() => handleDelete(file)}
                                        disabled={busyUuid === file.file_uuid}
                                        title="Delete file"
                                        aria-label={`Delete ${file.original_name}`}
                                    >
                                        <Trash2 size={18} />
                                    </button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
