
import { useRef, useState } from "react";
import { Upload, File, X, CheckCircle } from "lucide-react";
import { uploadFile } from "../api/fileApi";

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

export default function FileUpload({ onUploaded }) {
    const inputRef = useRef(null);

    const [file, setFile] = useState(null);
    const [progress, setProgress] = useState(0);
    const [uploading, setUploading] = useState(false);
    const [error, setError] = useState("");
    const [uploaded, setUploaded] = useState(false);

    const handleFile = (selectedFile) => {
        if (!selectedFile) return;

        // A different file gets a different key from idempotencyKeyFor(),
        // because the key is tied to the file's name, size and lastModified.
        setFile(selectedFile);

        setProgress(0);
        setUploaded(false);
        setError("");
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

            setUploaded(true);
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
        <div className="upload-card">

            <div className="upload-icon">
                <Upload size={32} />
            </div>

            <h2>Upload your file</h2>

            <p>PDF, images or documents up to 10 MB</p>

            <input
                ref={inputRef}
                type="file"
                hidden
                onChange={(e) => handleFile(e.target.files[0])}
            />

            <button
                className="select-button"
                onClick={() => inputRef.current.click()}
                disabled={uploading}
            >
                Select File
            </button>

            {file && (
                <div className="selected-file">
                    <File size={22} />

                    <div className="file-info">
                        <strong>{file.name}</strong>
                        <small>
                            {(file.size / 1024 / 1024).toFixed(2)} MB
                        </small>
                    </div>

                    <button
                        onClick={() => setFile(null)}
                        disabled={uploading}
                    >
                        <X size={18} />
                    </button>
                </div>
            )}

            {uploading && (
                <div className="progress-container">
                    <div className="progress-bar">
                        <div
                            className="progress-fill"
                            style={{ width: `${progress}%` }}
                        />
                    </div>

                    <p>Uploading: {progress}%</p>
                </div>
            )}

            {uploaded && (
                <p className="success">
                    <CheckCircle size={18} />
                    Upload successful!
                </p>
            )}

            {error && <p className="error">{error}</p>}

            <button
                className="upload-button"
                disabled={!file || uploading || uploaded}
                onClick={handleUpload}
            >
                {uploading ? "Uploading..." : "Upload File"}
            </button>

        </div>
    );
}
