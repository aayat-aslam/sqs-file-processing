import { useState } from "react";
import { FileText } from "lucide-react";

/**
 * Shows an image preview of the uploaded file, or a file icon when the file
 * is not an image or the preview cannot be loaded.
 */
export default function FileThumbnail({ file }) {
    const [failed, setFailed] = useState(false);

    if (!file.thumbnail_url || failed) {
        return (
            <div className="file-thumbnail file-thumbnail-icon">
                <FileText size={24} />
            </div>
        );
    }

    return (
        <img
            className="file-thumbnail"
            src={file.thumbnail_url}
            alt={file.original_name}
            loading="lazy"
            onError={() => setFailed(true)}
        />
    );
}
