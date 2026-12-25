const relativeTime = new Intl.RelativeTimeFormat(undefined, { numeric: "auto" });

const UNITS = [
    ["year", 60 * 60 * 24 * 365],
    ["month", 60 * 60 * 24 * 30],
    ["day", 60 * 60 * 24],
    ["hour", 60 * 60],
    ["minute", 60],
];

/**
 * "just now", "3 minutes ago", "yesterday", ...
 */
export const timeAgo = (value) => {
    if (!value) return "";

    const seconds = Math.round((new Date(value).getTime() - Date.now()) / 1000);

    if (Math.abs(seconds) < 45) return "just now";

    for (const [unit, unitSeconds] of UNITS) {
        if (Math.abs(seconds) >= unitSeconds) {
            return relativeTime.format(Math.round(seconds / unitSeconds), unit);
        }
    }

    return relativeTime.format(Math.round(seconds / 60), "minute");
};

export const formatBytes = (bytes) => {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;

    return `${(bytes / 1024 / 1024).toFixed(2)} MB`;
};
