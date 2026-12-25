
import axios from "axios";

const api = axios.create({
    baseURL: import.meta.env.VITE_API_BASE_URL,
    headers: {
        Accept: "application/json",
    },
});

export const uploadFile = (file, idempotencyKey, onProgress) => {
    const formData = new FormData();

    formData.append("file", file);

    return api.post("/files", formData, {
        headers: {
            "Idempotency-Key": idempotencyKey,
        },
        onUploadProgress: (event) => {
            if (event.total) {
                const progress = Math.round(
                    (event.loaded * 100) / event.total
                );

                onProgress(progress);
            }
        },
    });
};

export const getFiles = () => {
    return api.get("/files");
};

export const getFile = (uuid) => {
    return api.get(`/files/${uuid}`);
};

export const getFileDownloadUrl = (uuid) => {
    return api.get(`/files/${uuid}/download`);
};

export const retryFile = (uuid) => {
    return api.post(`/files/${uuid}/retry`);
};

export const deleteFile = (uuid) => {
    return api.delete(`/files/${uuid}`);
};

export default api;
