
import { useCallback, useEffect, useState } from "react";
import { Download, RefreshCw, Trash2 } from "lucide-react";
import { deleteFile, getFileDownloadUrl, getFiles, retryFile } from "../api/fileApi";
import FileThumbnail from "./FileThumbnail";
import StatusBadge from "./StatusBadge";

export default function FileList({ refreshKey }) {
    const [files, setFiles] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");
    const [deletingUuid, setDeletingUuid] = useState(null);

    const fetchFiles = useCallback(async () => {
        try {
            const response = await getFiles();
            setFiles(response.data.data);
            setError("");
        } catch {
            setError("Unable to load files.");
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        fetchFiles();

        const timer = setInterval(fetchFiles, 5000);

        return () => clearInterval(timer);
    }, [fetchFiles, refreshKey]);

    const handleDownload = async (uuid) => {
        try {
            const response = await getFileDownloadUrl(uuid);

            // The signed URL is served with Content-Disposition: attachment, so
            // the browser saves the file and this page stays open.
            const link = document.createElement("a");
            link.href = response.data.download_url;
            link.download = response.data.filename ?? "";
            document.body.appendChild(link);
            link.click();
            link.remove();
        } catch {
            alert("Unable to download file.");
        }
    };

    const handleRetry = async (uuid) => {
        try {
            await retryFile(uuid);
            await fetchFiles();
        } catch (error) {
            alert(
                error.response?.data?.message ||
                "Unable to retry processing."
            );
        }
    };

    const handleDelete = async (file) => {
        const confirmed = window.confirm(
            `Delete "${file.original_name}"? This will permanently remove it from the system and cannot be undone.`
        );

        if (!confirmed) return;

        setDeletingUuid(file.file_uuid);

        try {
            await deleteFile(file.file_uuid);

            setFiles((current) =>
                current.filter((item) => item.file_uuid !== file.file_uuid)
            );
        } catch (error) {
            alert(
                error.response?.data?.message ||
                "Unable to delete file."
            );
        } finally {
            setDeletingUuid(null);
        }
    };

    if (loading) return <p>Loading files...</p>;

    return (
        <div className="file-list">

            <div className="section-heading">
                <h2>Uploaded Files</h2>

                <button onClick={fetchFiles}>
                    <RefreshCw size={16} />
                    Refresh
                </button>
            </div>

            {error && <p className="error">{error}</p>}

            {files.length === 0 && (
                <p>No files uploaded yet.</p>
            )}

            {files.map((file) => (
                <div className="file-row" key={file.file_uuid}>

                    <FileThumbnail file={file} />

                    <div className="file-info">
                        <strong>{file.original_name}</strong>

                        <small>
                            {file.file_uuid}
                        </small>
                    </div>

                    <StatusBadge status={file.status} />

                    {file.status === "completed" && (
                        <button
                            onClick={() => handleDownload(file.file_uuid)}
                            title="Download original file"
                        >
                            <Download size={18} />
                        </button>
                    )}

                    {file.status === "failed" && (
                        <button
                            onClick={() => handleRetry(file.file_uuid)}
                        >
                            Retry
                        </button>
                    )}

                    {file.status !== "processing" && (
                        <button
                            className="delete-button"
                            onClick={() => handleDelete(file)}
                            disabled={deletingUuid === file.file_uuid}
                            title="Delete file"
                            aria-label={`Delete ${file.original_name}`}
                        >
                            <Trash2 size={18} />
                        </button>
                    )}

                </div>
            ))}

        </div>
    );
}
