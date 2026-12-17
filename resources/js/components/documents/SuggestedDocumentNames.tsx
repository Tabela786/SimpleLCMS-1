import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import {
    DOCUMENT_TYPES,
    suggestDocumentName,
    type DocumentTypeName,
    type NamedUpload,
} from '@/lib/documentName';

interface Props {
    matterNumber: string;
    items: NamedUpload[];
    onChange: (items: NamedUpload[]) => void;
}

/**
 * One row per file: pick a type, accept or edit the suggested name, or keep
 * the original. Nothing here is uploaded until the parent says so.
 */
export function SuggestedDocumentNames({ matterNumber, items, onChange }: Props) {
    if (items.length === 0) return null;

    const update = (id: string, patch: Partial<NamedUpload>) => {
        onChange(items.map((item) => (item.id === id ? { ...item, ...patch } : item)));
    };

    return (
        <div className="space-y-3">
            <div>
                <Label className="text-sm font-medium">Suggested names</Label>
                <p className="mt-0.5 text-xs text-muted-foreground">
                    Accept the suggestion, edit it, or keep the original. The original file name is kept on the record.
                </p>
            </div>
            {items.map((item) => (
                <div key={item.id} className="space-y-2 rounded-lg border border-border/60 p-3">
                    <div className="flex items-start justify-between gap-2">
                        <p className="min-w-0 truncate text-xs text-muted-foreground" title={item.file.name}>
                            Original: {item.file.name}
                        </p>
                        <button
                            type="button"
                            className="shrink-0 text-xs font-medium text-muted-foreground hover:text-foreground"
                            onClick={() => onChange(items.filter((row) => row.id !== item.id))}
                        >
                            Remove
                        </button>
                    </div>
                    <div className="space-y-1.5">
                        <Label className="text-xs font-medium">Document type</Label>
                        <Select
                            value={item.documentType}
                            disabled={item.useOriginal}
                            onValueChange={(value) => {
                                const documentType = value as DocumentTypeName;
                                update(item.id, {
                                    documentType,
                                    name: item.edited
                                        ? item.name
                                        : suggestDocumentName(matterNumber, item.file.name, documentType),
                                });
                            }}
                        >
                            <SelectTrigger className="h-10">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {DOCUMENT_TYPES.map((type) => (
                                    <SelectItem key={type} value={type}>{type}</SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="space-y-1.5">
                        <Label className="text-xs font-medium">File name</Label>
                        <Input
                            className="h-10"
                            value={item.useOriginal ? item.file.name : item.name}
                            disabled={item.useOriginal}
                            onChange={(e) => update(item.id, { name: e.target.value, edited: true })}
                        />
                    </div>
                    <button
                        type="button"
                        className="text-xs font-medium text-primary"
                        onClick={() => {
                            if (item.useOriginal) {
                                update(item.id, {
                                    useOriginal: false,
                                    edited: false,
                                    name: suggestDocumentName(matterNumber, item.file.name, item.documentType),
                                });
                                return;
                            }
                            update(item.id, { useOriginal: true });
                        }}
                    >
                        {item.useOriginal ? 'Use suggested name' : 'Keep original name'}
                    </button>
                </div>
            ))}
        </div>
    );
}
