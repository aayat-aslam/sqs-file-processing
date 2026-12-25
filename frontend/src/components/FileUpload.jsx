
import { useRef, useState } from "react";
import { UploadCloud, File, X } from "lucide-react";
import { uploadFile } from "../api/fileApi";
import { formatBytes } from "../utils/format";

const MAX_FILE_SIZE = 10 * 1024 * 1024;

const PENDING_UPLOAD_STORAGE_KEY = "pendingUpload";

const fingerprintOf = (file) =>
    `${file.name}:${file.size}:${file.lastModified}`;

/**
 * Return the idempotency key for this file, reusing the one from an earlier
 * unfinished attempt so a retry never creates a duplicate upload.
 */
const idempotencyKeyFor = (file) => {
    const fingerprint = fingerprintOf(file);

    try {
        const pending = JSON.parse(
            sessionStorage.getItem(PENDING_UPLOAD_STORAGE_KEY)
        );

        if (pending?.fingerprint === fingerprint && pending.key) {
            return pending.key;
        }
    } catch {
        // Ignore unreadable storage and start a new key.
    }

    const key = crypto.randomUUID();

    sessionStorage.setItem(
        PENDING_UPLOAD_STORAGE_KEY,
        JSON.stringify({ fingerprint, key })
    );

    return key;
};

export default function FileUpload({ onUploaded, notify }) {
    const inputRef = useRef(null);

    const [file, setFile] = useState(null);
    const [progress, setProgress] = useState(0);
    const [uploading, setUploading] = useState(false);
    const [error, setError] = useState("");
    const [dragging, setDragging] = useState(false);

    const handleFile = (selectedFile) => {
        if (!selectedFile) return;

        if (selectedFile.size > MAX_FILE_SIZE) {
            setError(`"${selectedFile.name}" is ${formatBytes(selectedFile.size)}. The maximum is 10 MB.`);
            return;
        }

        // A different file gets a different key from idempotencyKeyFor(),
        // because the key is tied to the file's name, size and lastModified.
        setFile(selectedFile);
        setProgress(0);
        setError("");
    };

    const clearFile = () => {
        setFile(null);
        setProgress(0);

        if (inputRef.current) inputRef.current.value = "";
    };

    const handleDrop = (event) => {
        event.preventDefault();
        setDragging(false);

        if (!uploading) handleFile(event.dataTransfer.files[0]);
    };

    const handleUpload = async () => {
        if (!file || uploading) return;

        setUploading(true);
        setError("");

        try {
            // Reuses the stored key when retrying the same file, even after a reload.
            const response = await uploadFile(
                file,
                idempotencyKeyFor(file),
                setProgress
            );

            sessionStorage.removeItem(PENDING_UPLOAD_STORAGE_KEY);

            notify?.(`"${file.name}" uploaded. Processing will start shortly.`);
            clearFile();
            onUploaded(response.data);

        } catch (err) {
            setError(
                err.response?.data?.message ||
                "Network error. Please retry."
            );

        } finally {
            setUploading(false);
        }
    };

    return (
        <section className="card upload-card">
            <div className="card-header">
                <h2>Upload a file</h2>
                <p>Stored in S3 and processed in the background.</p>
            </div>

            <div
                className={`dropzone${dragging ? " is-dragging" : ""}${uploading ? " is-disabled" : ""}`}
                role="button"
                tabIndex={0}
                onClick={() => !uploading && inputRef.current.click()}
                onKeyDown={(event) => {
                    if ((event.key === "Enter" || event.key === " ") && !uploading) {
                        event.preventDefault();
                        inputRef.current.click();
                    }
                }}
                onDragOver={(event) => {
                    event.preventDefault();
                    setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={handleDrop}
            >
                <div className="dropzone-icon">
                    <UploadCloud size={28} />
                </div>
                <p className="dropzone-title">
                    <span className="link-text">Click to browse</span> or drag a file here
                </p>
                <p className="dropzone-hint">Images, PDFs or documents · up to 10 MB</p>
            </div>

            <input
                ref={inputRef}
                type="file"
                hidden
                onChange={(event) => handleFile(event.target.files[0])}
            />

            {file && (
                <div className="selected-file">
                    <div className="selected-file-icon">
                        <File size={20} />
                    </div>

                    <div className="file-info">
                        <strong title={file.name}>{file.name}</strong>
                        <small>{formatBytes(file.size)}</small>
                    </div>

                    <button
                        className="icon-button"
                        onClick={clearFile}
                        disabled={uploading}
                        aria-label="Remove selected file"
                        title="Remove"
                    >
                        <X size={18} />
                    </button>
                </div>
            )}

            {uploading && (
                <div className="progress" aria-label="Upload progress">
                    <div className="progress-bar">
                        <div
                            className="progress-fill"
                            style={{ width: `${progress}%` }}
                        />
                    </div>
                    <span>{progress}%</span>
                </div>
            )}

            {error && <p className="form-error" role="alert">{error}</p>}

            <button
                className="button button-primary button-block"
                disabled={!file || uploading}
                onClick={handleUpload}
            >
                {uploading ? "Uploading…" : "Upload file"}
            </button>
        </section>
    );
}
