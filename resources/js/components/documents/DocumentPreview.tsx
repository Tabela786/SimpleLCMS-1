import { useEffect, useState } from 'react';
import { Download, FileText, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent } from '@/components/ui/dialog';

interface PreviewPayload {
    name: string;
    kind: 'pdf' | 'image' | 'html' | 'text' | 'sheets' | 'slides' | 'fallback';
    html?: string;
    text?: string;
    message?: string;
    view_url?: string;
    download_url?: string;
    sheets?: { name: string; rows: string[][]; truncated?: boolean }[];
    slides?: { number: number; text: string }[];
}

export default function DocumentPreview({
    documentId,
    name,
    onClose,
}: {
    documentId: string;
    name: string;
    onClose: () => void;
}) {
    const [preview, setPreview] = useState<PreviewPayload | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [sheet, setSheet] = useState(0);

    useEffect(() => {
        let cancelled = false;
        setPreview(null);
        setError(null);
        setSheet(0);
        fetch(`/documents/${documentId}/preview`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(async (response) => {
                if (!response.ok) throw new Error('preview');
                return response.json();
            })
            .then((payload) => {
                if (!cancelled) setPreview(payload);
            })
            .catch(() => {
                if (!cancelled) setError('This file could not be previewed.');
            });

        return () => {
            cancelled = true;
        };
    }, [documentId]);

    const downloadUrl = preview?.download_url || `/documents/${documentId}/download`;

    return (
        <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
            <DialogContent className="max-w-5xl w-full h-[90vh] flex flex-col p-0 gap-0 [&>button]:hidden">
                <div className="flex items-center justify-between px-5 py-3 border-b shrink-0">
                    <span className="text-sm font-medium truncate">{preview?.name || name}</span>
                    <div className="flex items-center gap-2 shrink-0 ml-4">
                        <Button variant="outline" size="sm" asChild>
                            <a href={downloadUrl} download>
                                <Download className="h-3.5 w-3.5 mr-1" />
                                Download
                            </a>
                        </Button>
                        <Button variant="ghost" size="icon" className="h-8 w-8" onClick={onClose}>
                            <X className="h-4 w-4" />
                        </Button>
                    </div>
                </div>
                <div className="flex-1 overflow-auto bg-muted/20">
                    {!preview && !error && <p className="p-6 text-sm text-muted-foreground">Opening preview…</p>}
                    {error && <Fallback message={error} downloadUrl={downloadUrl} />}
                    {preview?.kind === 'pdf' && (
                        <iframe src={preview.view_url} title={preview.name} className="w-full h-full border-0" />
                    )}
                    {preview?.kind === 'image' && (
                        <div className="h-full flex items-center justify-center p-6">
                            <img src={preview.view_url} alt={preview.name} className="max-h-full max-w-full object-contain rounded shadow" />
                        </div>
                    )}
                    {preview?.kind === 'html' && (
                        <iframe
                            title={preview.name}
                            sandbox=""
                            srcDoc={`<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:Georgia,serif;padding:24px;color:#1f2937;line-height:1.5} table{border-collapse:collapse;width:100%} td{border:1px solid #e5e7eb;padding:6px 8px} h1,h2,h3{margin:0.8em 0 0.3em}</style></head><body>${preview.html || ''}</body></html>`}
                            className="w-full h-full border-0 bg-white"
                        />
                    )}
                    {preview?.kind === 'text' && (
                        <pre className="whitespace-pre-wrap p-6 text-sm text-foreground">{preview.text}</pre>
                    )}
                    {preview?.kind === 'sheets' && preview.sheets && (
                        <div className="p-4 space-y-3">
                            <div className="flex flex-wrap gap-2">
                                {preview.sheets.map((item, index) => (
                                    <button
                                        key={item.name}
                                        type="button"
                                        onClick={() => setSheet(index)}
                                        className={`rounded-full px-3 py-1 text-xs font-semibold ${sheet === index ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'}`}
                                    >
                                        {item.name}
                                    </button>
                                ))}
                            </div>
                            <div className="overflow-auto rounded-lg border border-border/60 bg-white">
                                <table className="min-w-full text-sm">
                                    <tbody>
                                        {(preview.sheets[sheet]?.rows || []).map((row, rowIndex) => (
                                            <tr key={rowIndex} className="border-b border-border/40">
                                                {row.map((cell, cellIndex) => (
                                                    <td key={cellIndex} className="px-3 py-1.5 whitespace-nowrap">{cell}</td>
                                                ))}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            {preview.sheets[sheet]?.truncated && (
                                <p className="text-xs text-muted-foreground">Only the first rows are shown. Download the file to see the rest.</p>
                            )}
                        </div>
                    )}
                    {preview?.kind === 'slides' && (
                        <div className="p-4 space-y-3">
                            {(preview.slides || []).map((slide) => (
                                <div key={slide.number} className="rounded-xl border border-border/60 bg-white p-4">
                                    <p className="text-xs font-semibold text-muted-foreground">Slide {slide.number}</p>
                                    <p className="mt-2 whitespace-pre-wrap text-sm text-foreground">{slide.text}</p>
                                </div>
                            ))}
                        </div>
                    )}
                    {preview?.kind === 'fallback' && (
                        <Fallback message={preview.message || 'Preview is not available for this file.'} downloadUrl={downloadUrl} />
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}

function Fallback({ message, downloadUrl }: { message: string; downloadUrl: string }) {
    return (
        <div className="h-full flex flex-col items-center justify-center gap-4 text-muted-foreground p-6">
            <FileText className="h-16 w-16 text-muted-foreground/30" />
            <p className="text-sm text-center max-w-md">{message}</p>
            <Button variant="outline" size="sm" asChild>
                <a href={downloadUrl} download>
                    <Download className="h-3.5 w-3.5 mr-1" />
                    Download
                </a>
            </Button>
        </div>
    );
}
