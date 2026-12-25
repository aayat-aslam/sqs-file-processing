import { useCallback, useEffect, useState } from "react";
import { getFiles } from "../api/fileApi";

/**
 * Loads the file list and status counts, and refreshes them on an interval.
 */
export default function useFiles(intervalMs = 5000) {
    const [files, setFiles] = useState([]);
    const [statusCounts, setStatusCounts] = useState(null);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");
    const [lastUpdated, setLastUpdated] = useState(null);

    const refresh = useCallback(async () => {
        try {
            const { data } = await getFiles();

            setFiles(data.data);
            setStatusCounts(data.meta?.status_counts ?? null);
            setTotal(data.meta?.total ?? data.data.length);
            setError("");
            setLastUpdated(new Date());
        } catch {
            setError("Unable to load files. Check that the API is running.");
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        refresh();

        const timer = setInterval(refresh, intervalMs);

        return () => clearInterval(timer);
    }, [refresh, intervalMs]);

    const removeFile = useCallback((uuid) => {
        setFiles((current) => current.filter((file) => file.file_uuid !== uuid));
    }, []);

    return { files, statusCounts, total, loading, error, lastUpdated, refresh, removeFile };
}
