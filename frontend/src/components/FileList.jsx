
import { useCallback, useEffect, useState } from "react";
import { Download, RefreshCw, FileText } from "lucide-react";
import { getFileDownloadUrl, getFiles, retryFile } from "../api/fileApi";
import StatusBadge from "./StatusBadge";

export default function FileList({ refreshKey }) {
    const [files, setFiles] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");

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
        // Open the tab synchronously, while still inside the click, so popup
        // blockers allow it; point it at the signed URL once it arrives.
        const downloadWindow = window.open("", "_blank");

        try {
            const response = await getFileDownloadUrl(uuid);

            if (downloadWindow) {
                downloadWindow.opener = null;
                downloadWindow.location.href = response.data.download_url;
            } else {
                window.location.assign(response.data.download_url);
            }
        } catch {
            downloadWindow?.close();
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

                    <FileText size={25} />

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
                            title="Download processed file"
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

                </div>
            ))}

        </div>
    );
}
