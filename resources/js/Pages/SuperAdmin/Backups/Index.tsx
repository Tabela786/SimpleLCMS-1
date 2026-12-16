import { Head, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn, formatDate } from '@/lib/utils';
import { Download, Trash2, Upload, HardDrive, AlertCircle } from 'lucide-react';
import { useState } from 'react';

interface Backup {
    filename: string;
    verified: boolean;
    encrypted: boolean;
    has_database: boolean;
    has_files: boolean;
    size: number;
    created_at: number;
    created_at_formatted: string;
    size_formatted: string;
}

interface LastAutomatic {
    ran_at: string;
    ran_at_display: string;
    succeeded: boolean;
    encrypted: boolean | null;
    message: string | null;
    filename: string | null;
}

interface Props {
    backups: Backup[];
    uploadLimit: number;
    scheduleLabel: string;
    retentionDays: number;
    offServerCopy: string;
    lastAutomatic: LastAutomatic | null;
    encryptionKeySet: boolean;
}


const Choice = ({ id, checked, onChange, disabled, label, hint }: {
    id: string; checked: boolean; onChange: (v: boolean) => void;
    disabled?: boolean; label: string; hint: string;
}) => (
    <label
        htmlFor={id}
        className={cn(
            'flex items-start gap-3 rounded-xl border p-3 transition-colors',
            disabled
                ? 'border-border/40 bg-muted/20 opacity-60 cursor-not-allowed'
                : checked
                    ? 'border-primary/40 bg-secondary/40 cursor-pointer'
                    : 'border-border/60 hover:bg-muted/30 cursor-pointer',
        )}
    >
        <input
            id={id}
            type="checkbox"
            checked={checked}
            disabled={disabled}
            onChange={(e) => onChange(e.target.checked)}
            className="mt-0.5 h-4 w-4 shrink-0 rounded border-border accent-primary"
        />
        <span className="min-w-0">
            <span className="block text-sm font-semibold text-foreground">{label}</span>
            <span className="block text-xs text-muted-foreground">{hint}</span>
        </span>
    </label>
);

export default function BackupsIndex({
    backups, uploadLimit, scheduleLabel, retentionDays, offServerCopy, lastAutomatic, encryptionKeySet,
}: Props) {
    const [creating, setCreating] = useState(false);
    const [restoreProcessing, setRestoreProcessing] = useState(false);

    const [includeDatabase, setIncludeDatabase] = useState(true);
    const [includeFiles, setIncludeFiles] = useState(true);

    const handleCreateBackup = () => {
        if (!includeDatabase && !includeFiles) {
            alert('Choose at least one thing to back up.');
            return;
        }
        if (confirm('Create a new backup? This may take several minutes.')) {
            setCreating(true);
            router.post('/superadmin/backups', {
                include_database: includeDatabase,
                include_files: includeFiles,
            }, {
                onFinish: () => setCreating(false),
            });
        }
    };

    const handleDeleteBackup = (filename: string) => {
        if (confirm('Are you sure you want to delete this backup? This cannot be undone.')) {
            router.delete(`/superadmin/backups/${filename}`);
        }
    };

    const [selectedBackup, setSelectedBackup] = useState('');
    const [restoreDatabase, setRestoreDatabase] = useState(true);
    const [restoreFiles, setRestoreFiles] = useState(true);

    const chosen = backups.find((b) => b.filename === selectedBackup) ?? null;

    const handleRestoreBackup = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();

        if (!selectedBackup) {
            alert('Choose a backup to restore.');
            return;
        }

        if (!confirm('WARNING: This will completely replace the current database and files. Are you absolutely sure?')) {
            return;
        }

        setRestoreProcessing(true);
        router.post('/superadmin/backups/restore', { filename: selectedBackup }, {
            onFinish: () => setRestoreProcessing(false),
            onError: () => setRestoreProcessing(false),
        });
    };

    const [uploadFile, setUploadFile] = useState<File | null>(null);
    const [uploadConfirmation, setUploadConfirmation] = useState('');
    const [uploadDatabase, setUploadDatabase] = useState(true);
    const [uploadFiles, setUploadFiles] = useState(true);
    const [uploading, setUploading] = useState(false);
    const [uploadProgress, setUploadProgress] = useState(0);
    const [uploadError, setUploadError] = useState<string | null>(null);

    // Keep each slice well below PHP's post_max_size: the request is rejected
    // before Laravel runs if the whole archive is posted in one go. The server
    // reports the smaller of upload_max_filesize and post_max_size.
    const CHUNK_SIZE = uploadLimit > 0
        ? Math.min(10 * 1024 * 1024, Math.floor(uploadLimit * 0.8))
        : 10 * 1024 * 1024;
    const chunkSizeMb = Math.max(1, Math.round((CHUNK_SIZE / (1024 * 1024)) * 10) / 10);

    const handleUploadRestore = async (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        setUploadError(null);

        if (!uploadFile) {
            alert('Choose a backup file to upload.');
            return;
        }

        if (uploadConfirmation !== 'RESTORE') {
            alert('Type RESTORE to confirm.');
            return;
        }

        if (!uploadDatabase && !uploadFiles) {
            alert('Choose at least one thing to restore.');
            return;
        }

        if (!confirm('WARNING: This will completely replace the current database and files with the uploaded backup. Are you absolutely sure?')) {
            return;
        }

        const uploadId = (crypto.randomUUID?.() ?? Array.from(crypto.getRandomValues(new Uint8Array(16)))
            .map((byte) => byte.toString(16).padStart(2, '0'))
            .join('')).replace(/-/g, '');
        const total = Math.max(1, Math.ceil(uploadFile.size / CHUNK_SIZE));
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

        setUploading(true);
        setUploadProgress(0);

        try {
            for (let index = 0; index < total; index++) {
                const body = new FormData();
                body.append('upload_id', uploadId);
                body.append('index', String(index));
                body.append('total', String(total));
                body.append(
                    'chunk',
                    uploadFile.slice(index * CHUNK_SIZE, (index + 1) * CHUNK_SIZE),
                    `${index}.part`,
                );

                const response = await fetch('/superadmin/backups/upload/chunk', {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
                    credentials: 'same-origin',
                    body,
                });

                if (!response.ok) {
                    const payload = await response.json().catch(() => ({}));
                    throw new Error(payload.message ?? `Upload failed at part ${index + 1} of ${total}.`);
                }

                setUploadProgress(Math.round(((index + 1) / total) * 100));
            }

            router.post('/superadmin/backups/upload/complete', {
                upload_id: uploadId,
                total,
                original_name: uploadFile.name,
                confirmation: uploadConfirmation,
                restore_database: uploadDatabase,
                restore_files: uploadFiles,
            }, {
                preserveScroll: true,
                onFinish: () => setUploading(false),
                onError: (errors) => {
                    setUploading(false);
                    setUploadError(Object.values(errors)[0] ?? 'The restore could not be started.');
                },
                onSuccess: () => {
                    setUploadFile(null);
                    setUploadConfirmation('');
                    setUploadProgress(0);
                },
            });
        } catch (error) {
            setUploading(false);
            setUploadError(error instanceof Error ? error.message : 'The upload failed.');
        }
    };

    return (
        <AppLayout title="System Backups">
            <Head title="System Backups" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">System Backups</h1>
                    <p className="text-muted-foreground">
                        Manage application backups and restore from previous snapshots
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Automatic backups</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-2 text-sm">
                        <p><span className="font-semibold">Automatic backups:</span> {scheduleLabel}</p>
                        <p>
                            <span className="font-semibold">Last automatic backup:</span>{' '}
                            {lastAutomatic ? (
                                <>
                                    {lastAutomatic.ran_at_display}{' '}
                                    {lastAutomatic.succeeded ? 'Succeeded' : 'Failed'}
                                    {lastAutomatic.succeeded && lastAutomatic.encrypted ? ' — Encrypted' : ''}
                                    {!lastAutomatic.succeeded && lastAutomatic.message
                                        ? ` — ${lastAutomatic.message}`
                                        : ''}
                                </>
                            ) : (
                                'None yet'
                            )}
                        </p>
                        <p><span className="font-semibold">Keep backups for:</span> {retentionDays} days</p>
                        <p>{offServerCopy}</p>
                        <p className="text-xs text-muted-foreground">
                            Firm logos and user photos are included. The settings file (.env) is not. A copy kept off this server is not set up yet.
                        </p>
                        {!encryptionKeySet && (
                            <div className="rounded-md bg-destructive/10 border border-destructive/20 p-3 text-destructive">
                                The backup encryption key is not set on the server. A new backup will not be created until it is.
                            </div>
                        )}
                    </CardContent>
                </Card>

                <div className="grid gap-6 md:grid-cols-2">
                    {/* Create Backup Card */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Create New Backup</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="space-y-4">
                                <p className="text-sm text-muted-foreground">Choose what to include:</p>

                                <div className="grid gap-2 sm:grid-cols-2">
                                    <Choice
                                        id="include-database"
                                        checked={includeDatabase}
                                        onChange={setIncludeDatabase}
                                        label="Database"
                                        hint="Every firm, user, matter and invoice"
                                    />
                                    <Choice
                                        id="include-files"
                                        checked={includeFiles}
                                        onChange={setIncludeFiles}
                                        label="Documents"
                                        hint="Uploaded client files. Logos and photos are always included."
                                    />
                                </div>

                                <div className="rounded-md bg-warning/10 border border-warning/20 p-3">
                                    <div className="flex">
                                        <AlertCircle className="h-5 w-5 text-warning mr-2 flex-shrink-0" />
                                        <div>
                                            <p className="text-sm font-medium text-warning">Important</p>
                                            <p className="text-sm text-warning/80">
                                                Backup process may take several minutes. Do not interrupt. The file is encrypted before it is stored.
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <Button onClick={handleCreateBackup} disabled={creating} className="w-full">
                                    <HardDrive className="mr-2 h-4 w-4" />
                                    {creating ? 'Creating...' : 'Create Backup'}
                                </Button>
                            </div>
                        </CardContent>
                    </Card>

                    {/* Restore Backup Card */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Restore from Backup</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={handleRestoreBackup} className="space-y-4">
                                <div>
                                    <label htmlFor="restore-source" className="block text-sm font-medium mb-2">
                                        Choose a backup
                                    </label>
                                    <select
                                        id="restore-source"
                                        value={selectedBackup}
                                        onChange={(e) => setSelectedBackup(e.target.value)}
                                        className="block w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                        required
                                    >
                                        <option value="">Select a backup…</option>
                                        {backups.filter((b) => b.verified).map((b) => (
                                            <option key={b.filename} value={b.filename}>
                                                {b.created_at_formatted} — {b.size_formatted}
                                                {' — '}
                                                {[b.has_database && 'database', b.has_files && 'documents']
                                                    .filter(Boolean).join(' + ')}
                                            </option>
                                        ))}
                                    </select>
                                    <p className="text-xs text-muted-foreground mt-1">
                                        Only backups created by this system and passing their integrity check can be
                                        restored here. To restore a downloaded archive, upload it below.
                                    </p>
                                </div>

                                <div className="grid gap-2 sm:grid-cols-2">
                                    <Choice
                                        id="restore-database"
                                        checked={restoreDatabase && !!chosen?.has_database}
                                        onChange={setRestoreDatabase}
                                        disabled={!chosen?.has_database}
                                        label="Database"
                                        hint={chosen && !chosen.has_database
                                            ? 'Not included in this backup'
                                            : 'Replaces all current records'}
                                    />
                                    <Choice
                                        id="restore-files"
                                        checked={restoreFiles && !!chosen?.has_files}
                                        onChange={setRestoreFiles}
                                        disabled={!chosen?.has_files}
                                        label="Documents"
                                        hint={chosen && !chosen.has_files
                                            ? 'Not included in this backup'
                                            : 'Replaces documents, and logos or photos when the backup contains them'}
                                    />
                                </div>

                                <div className="rounded-md bg-destructive/10 border border-destructive/20 p-3">
                                    <div className="flex">
                                        <AlertCircle className="h-5 w-5 text-destructive mr-2 flex-shrink-0" />
                                        <div>
                                            <p className="text-sm font-medium text-destructive">Warning</p>
                                            <p className="text-sm text-destructive/80">
                                                This will completely overwrite the current system. All unsaved changes will be lost.
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <Button type="submit" disabled={restoreProcessing} variant="destructive" className="w-full">
                                    <Upload className="mr-2 h-4 w-4" />
                                    {restoreProcessing ? 'Restoring...' : 'Restore System'}
                                </Button>
                            </form>
                        </CardContent>
                    </Card>
                </div>

                {/* Upload & restore */}
                <Card>
                    <CardHeader>
                        <CardTitle>Upload a Downloaded Backup</CardTitle>
                        <p className="text-sm text-muted-foreground">
                            Restore a backup archive you downloaded earlier — for example after moving to a new server.
                        </p>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={handleUploadRestore} className="space-y-4">
                            <div>
                                <Label htmlFor="backup-file" className="mb-2 block">Backup archive (.tar.gz)</Label>
                                <label
                                    htmlFor="backup-file"
                                    className={cn(
                                        'flex cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-6 py-8 text-center transition-colors',
                                        uploadFile
                                            ? 'border-primary/50 bg-secondary/30'
                                            : 'border-border hover:border-primary/40 hover:bg-muted/30',
                                    )}
                                >
                                    <Upload className="h-7 w-7 text-primary" />
                                    <span className="text-sm font-semibold">
                                        {uploadFile ? uploadFile.name : 'Click to choose a backup file'}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {uploadFile
                                            ? `${(uploadFile.size / (1024 * 1024)).toFixed(1)} MB — sent in ${Math.max(1, Math.ceil(uploadFile.size / CHUNK_SIZE))} parts`
                                            : 'Only .tar.gz archives created by SimpleLawyer can be restored.'}
                                    </span>
                                    <input
                                        id="backup-file"
                                        type="file"
                                        accept=".gz,.tar.gz,application/gzip"
                                        className="sr-only"
                                        disabled={uploading}
                                        onChange={(e) => {
                                            setUploadFile(e.target.files?.[0] ?? null);
                                            setUploadError(null);
                                        }}
                                    />
                                </label>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    Large archives are uploaded in {chunkSizeMb} MB parts, so PHP upload limits do not block them.
                                </p>
                            </div>

                            <div className="grid gap-2 sm:grid-cols-2">
                                <Choice
                                    id="upload-database"
                                    checked={uploadDatabase}
                                    onChange={setUploadDatabase}
                                    disabled={uploading}
                                    label="Database"
                                    hint="Restores only if the archive contains it"
                                />
                                <Choice
                                    id="upload-files"
                                    checked={uploadFiles}
                                    onChange={setUploadFiles}
                                    disabled={uploading}
                                    label="Documents"
                                    hint="Restores only if the archive contains them"
                                />
                            </div>

                            <div>
                                <Label htmlFor="upload-confirmation">
                                    Type <span className="font-mono font-bold">RESTORE</span> to confirm
                                </Label>
                                <Input
                                    id="upload-confirmation"
                                    value={uploadConfirmation}
                                    onChange={(e) => setUploadConfirmation(e.target.value)}
                                    placeholder="RESTORE"
                                    autoComplete="off"
                                    disabled={uploading}
                                    className="mt-2 font-mono"
                                />
                            </div>

                            <div className="rounded-md bg-destructive/10 border border-destructive/20 p-3">
                                <div className="flex">
                                    <AlertCircle className="h-5 w-5 text-destructive mr-2 flex-shrink-0" />
                                    <div>
                                        <p className="text-sm font-medium text-destructive">This replaces the live system</p>
                                        <p className="text-sm text-destructive/80">
                                            The archive is checked before anything runs, but an uploaded backup is not
                                            signed by this server. Only upload files you trust.
                                        </p>
                                    </div>
                                </div>
                            </div>

                            {uploading && (
                                <div className="space-y-1">
                                    <div className="flex justify-between text-xs text-muted-foreground">
                                        <span>{uploadProgress >= 100 ? 'Restoring…' : 'Uploading parts…'}</span>
                                        <span>{uploadProgress}%</span>
                                    </div>
                                    <div className="h-2 overflow-hidden rounded-full bg-muted">
                                        <div
                                            className="h-full rounded-full bg-primary transition-all"
                                            style={{ width: `${uploadProgress}%` }}
                                        />
                                    </div>
                                </div>
                            )}

                            {uploadError && <p className="text-sm text-destructive">{uploadError}</p>}

                            <Button type="submit" disabled={uploading} variant="destructive" className="w-full">
                                <Upload className="mr-2 h-4 w-4" />
                                {uploading
                                    ? (uploadProgress >= 100 ? 'Restoring…' : `Uploading… ${uploadProgress}%`)
                                    : 'Upload & Restore'}
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                {/* Backup List */}
                <Card>
                    <CardHeader>
                        <CardTitle>Existing Backups</CardTitle>
                        <p className="text-sm text-muted-foreground">{backups.length} backup(s) available</p>
                    </CardHeader>
                    <CardContent>
                        {backups.length === 0 ? (
                            <div className="text-center py-10">
                                <HardDrive className="mx-auto h-12 w-12 text-muted-foreground" />
                                <h3 className="mt-4 text-lg font-medium">No backups found</h3>
                                <p className="mt-2 text-sm text-muted-foreground">
                                    Create your first backup using the button above.
                                </p>
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableHeaderRow>
                                            <TableHead>Filename</TableHead>
                                            <TableHead className="hidden md:table-cell">Size</TableHead>
                                            <TableHead className="hidden sm:table-cell">Date Created</TableHead>
                                            <TableHead className="text-right">Actions</TableHead>
                                        </TableHeaderRow>
                                    </TableHeader>
                                    <TableBody>
                                        {backups.map((backup) => (
                                            <TableRow key={backup.filename} className="last:border-0">
                                                <TableCell>
                                                    <div className="flex flex-wrap items-center gap-2 font-medium">
                                                        <span>{backup.filename}</span>
                                                        {backup.verified ? (
                                                            <Badge variant="outline" className="border-success/40 text-success">
                                                                Verified
                                                            </Badge>
                                                        ) : (
                                                            <Badge variant="outline" className="border-warning/40 text-warning">
                                                                Uploaded · unverified
                                                            </Badge>
                                                        )}
                                                        {backup.encrypted ? (
                                                            <Badge variant="outline" className="border-success/40 text-success">
                                                                Encrypted
                                                            </Badge>
                                                        ) : (
                                                            <Badge variant="outline" className="border-warning/40 text-warning">
                                                                Not encrypted
                                                            </Badge>
                                                        )}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="hidden md:table-cell">
                                                    <Badge variant="secondary">{backup.size_formatted}</Badge>
                                                </TableCell>
                                                <TableCell className="hidden sm:table-cell">
                                                    {formatDate(backup.created_at_formatted)}
                                                </TableCell>
                                                <TableCell className="text-right space-x-2">
                                                    <Button variant="outline" size="sm" asChild>
                                                        <a href={`/superadmin/backups/${backup.filename}`}>
                                                            <Download className="h-4 w-4 mr-1" />
                                                            Download
                                                        </a>
                                                    </Button>
                                                    <Button variant="destructive" size="sm" onClick={() => handleDeleteBackup(backup.filename)}
                                                    >
                                                        <Trash2 className="h-4 w-4 mr-1" />
                                                        Delete
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
