
import { useState } from "react";
import { CloudUpload } from "lucide-react";
import FileUpload from "./components/FileUpload";
import FileList from "./components/FileList";

export default function App() {
    const [refreshKey, setRefreshKey] = useState(0);

    const handleUploaded = () => {
        setRefreshKey((previous) => previous + 1);
    };

    return (
        <main className="container">

            <header className="header">
                <div className="brand">
                    <CloudUpload size={32} />

                    <div>
                        <h1>File Processing</h1>
                        <p>AWS S3 + SQS + Laravel</p>
                    </div>
                </div>
            </header>

            <FileUpload onUploaded={handleUploaded} />

            <FileList refreshKey={refreshKey} />

        </main>
    );
}
