import { sanitizeUploadFilename } from '@/lib/utils';

/**
 * Suggested file names for a matter upload.
 * Keep this in step with App\Support\DocumentName.
 * Shape: "{matter reference} {yyyy-mm-dd} {type} - {original name}"
 */
export const DOCUMENT_TYPES = [
    'Letter',
    'Email',
    'Witness statement',
    'Contract',
    'ID',
    'Court form',
    'Invoice',
    'Other',
] as const;

export type DocumentTypeName = (typeof DOCUMENT_TYPES)[number];

export interface NamedUpload {
    id: string;
    file: File;
    documentType: DocumentTypeName;
    name: string;
    edited: boolean;
    useOriginal: boolean;
}

export function todayStamp(date = new Date()): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Europe/London',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(date);
}

export function limitDocumentName(name: string, max = 255): string {
    if (name.length <= max) return name;
    const dot = name.lastIndexOf('.');
    const ext = dot > 0 && name.length - dot <= 12 ? name.slice(dot) : '';
    const room = Math.max(1, max - ext.length);
    return name.slice(0, room).trimEnd() + ext;
}

export function suggestDocumentName(
    matterNumber: string,
    originalName: string,
    type: string,
    date = todayStamp(),
): string {
    const original = sanitizeUploadFilename((originalName || '').trim() || 'document');
    const reference = matterNumber.trim() || 'MATTER';
    const safeType = (DOCUMENT_TYPES as readonly string[]).includes(type) ? type : 'Other';
    const name = `${reference} ${date} ${safeType} - ${original}`.replace(/\s+/g, ' ').trim();
    return limitDocumentName(name);
}

function makeId(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
        return crypto.randomUUID();
    }
    return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export function namedUploadsFromFiles(files: FileList | File[], matterNumber: string): NamedUpload[] {
    return Array.from(files).map((file) => ({
        id: makeId(),
        file,
        documentType: 'Other',
        name: suggestDocumentName(matterNumber, file.name, 'Other'),
        edited: false,
        useOriginal: false,
    }));
}

export function refreshSuggestedNames(items: NamedUpload[], matterNumber: string): NamedUpload[] {
    if (!matterNumber) return items;
    return items.map((item) => {
        if (item.edited || item.useOriginal) return item;
        return { ...item, name: suggestDocumentName(matterNumber, item.file.name, item.documentType) };
    });
}
