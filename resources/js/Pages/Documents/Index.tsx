import { useEffect, useRef, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Combobox } from '@/components/ui/combobox';
import { formatDate, formatDateTime, cn, matterComboboxOptions, hasAnyPermission, shortName, sanitizeUploadFilename } from '@/lib/utils';
import { ArrowLeft, ChevronDown, Download, Eye, FileText, Folder, FolderOpen, LayoutGrid, LayoutList, Paperclip, Search, Trash2, Upload, X } from 'lucide-react';
import type { Document, PaginatedData, PageProps } from '@/types';
import { useUploadQueue } from '@/hooks/useUploadQueue';
import { UploadQueueList } from '@/components/documents/UploadQueueList';
import { SuggestedDocumentNames } from '@/components/documents/SuggestedDocumentNames';
import { namedUploadsFromFiles, refreshSuggestedNames, type NamedUpload } from '@/lib/documentName';

interface MatchingFolder {
    path: string;
    name: string;
    document_count: number;
    matter_id: string;
    matter_name?: string | null;
    matter_number?: string | null;
}

interface RecentDocument {
    id: string;
    name: string;
    created_at?: string | null;
    matter_id: string;
    matter_name?: string | null;
    matter_number?: string | null;
}

interface Props {
    documents: PaginatedData<Document & { matter?: { id: string; name: string; matter_number?: string; status?: string }; uploadedBy?: { full_name: string } }>;
    matching_folders?: MatchingFolder[];
    recent_documents?: RecentDocument[];
    matters: { id: string; name: string; matter_number: string; status?: string }[];
    filters: { matter_id?: string; search?: string; status?: string };
}

const VIEW_KEY = 'documents-view';

function formatBytes(bytes: number | null): string {
    if (!bytes) return '—';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

const visibilityBadgeStyles: Record<string, string> = {
    success: 'bg-success/15 text-success border-success/25',
    secondary: 'bg-muted text-muted-foreground border-border',
};

export default function DocumentsIndex({ documents, matching_folders = [], recent_documents = [], matters, filters }: Props) {
    const { auth } = usePage<PageProps>().props;
    // Backend DocumentController mirrors these (module permission plus
    // matter assignment and the closed-file freeze, checked server-side).
    const can = (perms: string[]) => hasAnyPermission(auth.user?.permissions, perms);
    const canUploadDoc = can(['upload_documents', 'manage_documents']);
    const canDeleteDoc = can(['delete_documents', 'manage_documents']);
    const [uploadModalOpen, setUploadModalOpen] = useState(false);
    const fileRef = useRef<HTMLInputElement>(null);
    const [viewerDoc, setViewerDoc] = useState<{ id: string; name: string; mime_type?: string } | null>(null);
    const [activeFolder, setActiveFolder] = useState<string | null>(null);
    const [pendingFolder, setPendingFolder] = useState<string | null>(null);
    const [view, setView] = useState<'list' | 'grid'>('list');
    const statusFilter = filters.status === 'closed' || filters.status === 'all' ? filters.status : 'active';

    useEffect(() => {
        const saved = window.localStorage.getItem(VIEW_KEY);
        if (saved === 'grid' || saved === 'list') setView(saved);
    }, []);

    const chooseView = (next: 'list' | 'grid') => {
        setView(next);
        window.localStorage.setItem(VIEW_KEY, next);
    };

    const [uploadMatterId, setUploadMatterId] = useState('');
    const [pendingDocs, setPendingDocs] = useState<NamedUpload[]>([]);
    const chosenDocNames = useRef<Map<File, { name: string; useOriginal: boolean; documentType: string }>>(new Map());
    const [uploadClientVisible, setUploadClientVisible] = useState(false);
    const [uploadFolder, setUploadFolder] = useState('');
    const existingFolders = [...new Set(documents.data.map((d: any) => { let f=(d as any).folder; if (f==='General' || f==='GENERAL' || f==='GENERAL CASE DOCUMENTS') f=(d as any).matter?.name || f; return f; }).filter(Boolean))] as string[];

    // One request per file rather than one request carrying all of them --
    // that is what makes a live progress bar per file possible, and it means
    // one bad file among many fails on its own instead of taking the batch
    // down with it. See useUploadQueue for the concurrency/progress logic.
    const uploadQueue = useUploadQueue({
        url: '/documents',
        buildFormData: (file) => {
            const fd = new FormData();
            // Third arg overrides the multipart filename: straight quotes in
            // the raw name trip hosting WAF rules (generic "Upload failed").
            fd.append('file', file, sanitizeUploadFilename(file.name));
            fd.append('matter_id', uploadMatterId);
            const baseFromMatter = matters.find((m) => m.id === uploadMatterId)?.name?.trim() || '';
            const userFolder = uploadFolder.trim();

            // Build the full folder path — Windows-style nesting:
            //   activeFolder = "Smith v Jones/Correspondence"
            //   user types "Letters"  → "Smith v Jones/Correspondence/Letters"
            //   user types nothing    → "Smith v Jones/Correspondence" (stay in current)
            //   no activeFolder + user types "Letters" → "Smith v Jones/Letters"
            let rawFolder: string;
            if (activeFolder && userFolder && !userFolder.includes('/')) {
                // Inside a folder + simple subfolder name → nest it
                rawFolder = `${activeFolder}/${userFolder}`;
            } else if (userFolder) {
                // Full path provided — use as-is (must already include matter name)
                rawFolder = userFolder;
            } else if (activeFolder) {
                // No subfolder typed — stay in the current folder
                rawFolder = activeFolder;
            } else {
                // No active folder, no input — use matter root
                rawFolder = baseFromMatter || 'General';
            }

            fd.append('folder', rawFolder);
            fd.append('is_client_visible', uploadClientVisible ? '1' : '0');
            const chosen = chosenDocNames.current.get(file);
            if (chosen?.useOriginal) {
                fd.append('use_original', '1');
            } else if (chosen?.name) {
                fd.append('name', chosen.name);
                fd.append('document_type', chosen.documentType);
            }
            return fd;
        },
        // The document list is server-paginated Inertia state, so refresh it
        // once the whole batch has settled rather than after every file.
        onAllSettled: () => {
            // reload() always preserves scroll and state -- that is what
            // distinguishes it from a full visit -- so there is nothing else
            // to set here beyond which prop to refresh.
            router.reload({ only: ['documents', 'recent_documents'] });
        },
    });

    const uploadMatterNumber = matters.find((m) => m.id === uploadMatterId)?.matter_number ?? '';

    useEffect(() => {
        setPendingDocs((prev) => refreshSuggestedNames(prev, uploadMatterNumber));
    }, [uploadMatterNumber]);

    const openUploadModal = () => {
        uploadQueue.clearAll();
        setPendingDocs([]);
        setUploadMatterId('');
        setUploadClientVisible(false);
        setUploadFolder(activeFolder || '');
        setUploadModalOpen(true);
    };

    const handleFilesChosen = (fileList: FileList | null) => {
        if (!fileList || fileList.length === 0 || !uploadMatterNumber) return;
        setPendingDocs((prev) => [...prev, ...namedUploadsFromFiles(fileList, uploadMatterNumber)]);
        // Without this, choosing the exact same file(s) again fires no change
        // event the second time, since the input's value has not changed.
        if (fileRef.current) fileRef.current.value = '';
    };

    const uploadNamedDocuments = () => {
        if (pendingDocs.length === 0) return;
        pendingDocs.forEach((item) => {
            chosenDocNames.current.set(item.file, {
                name: item.name,
                useOriginal: item.useOriginal,
                documentType: item.documentType,
            });
        });
        uploadQueue.enqueue(pendingDocs.map((item) => item.file));
        setPendingDocs([]);
    };

    const handleDelete = (doc: { id: string; name: string }) => {
        if (!confirm(`Remove document "${doc.name}" from this matter? It will be kept on record and can be restored by a firm admin.`)) return;
        router.delete(`/documents/${doc.id}`);
    };

    const setFilter = (key: string, value: string) => {
        const actual = value === '_all' ? '' : value;
        router.get('/documents', { ...filters, [key]: actual || undefined }, { preserveState: true, replace: true });
    };

    // Server-side file-name search (debounced): the list is paginated, so
    // filtering must happen in the query, not over the visible page.
    const [search, setSearch] = useState(filters.search ?? '');
    const isFirstSearch = useRef(true);
    useEffect(() => {
        if (isFirstSearch.current) { isFirstSearch.current = false; return; }
        const t = setTimeout(() => {
            router.get('/documents', { ...filters, search: search.trim() || undefined }, { preserveState: true, replace: true });
        }, 300);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    useEffect(() => {
        if (!pendingFolder || (filters.search ?? '').trim() !== '') return;
        setActiveFolder(pendingFolder);
        setPendingFolder(null);
    }, [filters.search, pendingFolder]);

    return (
        <AppLayout title="Documents">
            <Head title="Documents" />

            <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">Documents</h1>
                    <p className="text-sm text-muted-foreground mt-1">All matters share a dedicated folder — uploads from a matter go to its own folder automatically.</p>
                </div>
                {canUploadDoc && (
                <Button onClick={openUploadModal} className="rounded-xl gap-2 bg-primary shadow-md hover:bg-primary-hover hover:shadow-lg transition-all">
                    <Upload className="h-4 w-4" />
                    Upload
                </Button>
                )}
            </div>

            {/* Filters */}
            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm mb-4">
                <CardContent className="p-4 flex flex-wrap items-center gap-3">
                    <div className="relative w-full sm:w-64">
                        <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
                        <Input
                            className="pl-9 h-9 rounded-xl"
                            placeholder="Search documents or folders…"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>
                    <div className="flex items-center gap-2 text-sm font-medium text-muted-foreground">
                        <FileText className="h-4 w-4" /> Filter by matter
                    </div>
                    <Combobox
                        options={[{ value: '_all', label: 'All matters', description: 'Show all' }, ...matterComboboxOptions(matters)]}
                        value={filters.matter_id || '_all'}
                        onChange={(v) => setFilter('matter_id', v)}
                        placeholder="All matters"
                        searchPlaceholder="Type matter name or ref…"
                        emptyText="No matters found."
                        className="w-64"
                    />
                    <div className="flex items-center gap-1 rounded-full border border-border/60 bg-muted/30 p-1">
                        {(['active', 'closed', 'all'] as const).map((status) => (
                            <button
                                key={status}
                                type="button"
                                onClick={() => setFilter('status', status)}
                                className={cn(
                                    'rounded-full px-3 py-1 text-xs font-semibold capitalize',
                                    statusFilter === status ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {status}
                            </button>
                        ))}
                    </div>
                    <div className="ml-auto flex items-center gap-1 rounded-full border border-border/60 bg-muted/30 p-1">
                        <button
                            type="button"
                            onClick={() => chooseView('list')}
                            className={cn('inline-flex items-center gap-1 rounded-full px-3 py-1 text-xs font-semibold', view === 'list' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground')}
                        >
                            <LayoutList className="h-3.5 w-3.5" /> List
                        </button>
                        <button
                            type="button"
                            onClick={() => chooseView('grid')}
                            className={cn('inline-flex items-center gap-1 rounded-full px-3 py-1 text-xs font-semibold', view === 'grid' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground')}
                        >
                            <LayoutGrid className="h-3.5 w-3.5" /> Grid
                        </button>
                    </div>
                </CardContent>
            </Card>

            {!search.trim() && !activeFolder && recent_documents.length > 0 && (
                <Card className="rounded-2xl border border-border/60 bg-card shadow-sm mb-4 overflow-hidden">
                    <div className="px-4 py-2.5 border-b border-border/60">
                        <p className="text-sm font-semibold text-foreground">Recent documents</p>
                    </div>
                    <div className="divide-y divide-border/40">
                        {recent_documents.map((doc) => (
                            <div key={doc.id} className="flex items-center gap-3 px-4 py-2">
                                <Paperclip className="h-4 w-4 shrink-0 text-muted-foreground" />
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">{doc.name}</p>
                                    <p className="truncate text-xs text-muted-foreground">
                                        {doc.matter_name ?? '—'}
                                        {doc.created_at ? ` · ${formatDate(doc.created_at)}` : ''}
                                    </p>
                                </div>
                                <Button variant="ghost" size="icon" className="h-7 w-7" title="View" onClick={() => setViewerDoc(doc)}>
                                    <Eye className="h-3.5 w-3.5" />
                                </Button>
                                <Button variant="ghost" size="icon" className="h-7 w-7" title="Download" asChild>
                                    <a href={`/documents/${doc.id}/download`} download>
                                        <Download className="h-3.5 w-3.5" />
                                    </a>
                                </Button>
                            </div>
                        ))}
                    </div>
                </Card>
            )}

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                <CardContent className="p-0">
                    {documents.data.length === 0 && matching_folders.length === 0 ? (
                        <div className="px-6 py-14 text-center">
                            <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-muted mb-3"><Paperclip className="h-6 w-6 text-muted-foreground/50" /></div>
                            <p className="text-sm font-semibold text-foreground">{search.trim() ? 'No documents match your search' : 'No documents found'}</p>
                            <p className="text-xs text-muted-foreground mt-1">{search.trim() ? 'Try a different file name or folder.' : 'Upload the first file — it will be saved to the matter\u2019s own folder.'}</p>
                        </div>
                    ) : (
                        (() => {
                            // ── Build folder tree from documents ──
                            // Every doc has a `folder` like "Smith v Jones/Correspondence/Letters"
                            // We need: top-level = matter folders, then subfolders nested inside.
                            const allDocs = documents.data as any[];

                            if (pendingFolder) {
                                return (
                                    <div className="p-6 text-center text-sm text-muted-foreground">Opening folder…</div>
                                );
                            }

                            // A search spans every folder. Matching folders are
                            // listed first; files appear only when their own
                            // name, original filename or version matches.
                            const docQuery = search.trim().toLowerCase();
                            const matchingDocs = allDocs;

                            // Collect every unique full folder path
                            const folderSet = new Set<string>();
                            allDocs.forEach((doc) => {
                                const f = doc.folder || doc.matter?.name || '';
                                if (f && f !== 'General' && f !== 'GENERAL' && f !== 'GENERAL CASE DOCUMENTS') folderSet.add(f);
                            });

                            // Active path segments
                            const activeSegments = activeFolder ? activeFolder.split('/') : [];

                            // Documents that live directly in the active folder (not in subfolders)
                            const docsInFolder = allDocs.filter((doc: any) => {
                                const f = doc.folder || doc.matter?.name || '';
                                const normalized = (f === 'General' || f === 'GENERAL' || f === 'GENERAL CASE DOCUMENTS') ? (doc.matter?.name || '') : f;
                                if (!activeFolder) {
                                    // Top level: show docs whose folder IS a top-level folder (no nesting)
                                    return normalized && !normalized.includes('/');
                                }
                                return normalized === activeFolder;
                            });

                            // Direct subfolders of the active folder
                            const subfolders: { name: string; fullPath: string; count: number }[] = [];
                            folderSet.forEach((fullPath) => {
                                if (!activeFolder) {
                                    // Top level: first segment = top-level folder
                                    const seg = fullPath.split('/')[0];
                                    if (seg && fullPath === seg || fullPath.startsWith(seg + '/')) {
                                        const existing = subfolders.find((s) => s.name === seg);
                                        if (existing) {
                                            existing.count++;
                                        } else {
                                            subfolders.push({ name: seg, fullPath: seg, count: 1 });
                                        }
                                    }
                                } else {
                                    // Inside a folder: find direct children
                                    if (fullPath.startsWith(activeFolder + '/')) {
                                        const remainder = fullPath.slice(activeFolder.length + 1);
                                        const childName = remainder.split('/')[0];
                                        if (childName) {
                                            const existing = subfolders.find((s) => s.name === childName);
                                            if (existing) {
                                                existing.count++;
                                            } else {
                                                subfolders.push({ name: childName, fullPath: `${activeFolder}/${childName}`, count: 1 });
                                            }
                                        }
                                    }
                                }
                            });

                            // Breadcrumb segments
                            const breadcrumbs = activeSegments.map((seg, i) => ({
                                label: seg,
                                path: activeSegments.slice(0, i + 1).join('/'),
                            }));

                            if (docQuery) {
                                const resultCount = matching_folders.length + matchingDocs.length;
                                const openMatchingFolder = (path: string) => {
                                    setPendingFolder(path);
                                    setSearch('');
                                };
                                return (
                                    <div>
                                        <div className="flex items-center justify-between gap-2 px-5 py-3 border-b border-border/60 bg-muted/20">
                                            <p className="text-xs text-muted-foreground">
                                                <span className="font-semibold text-foreground tabular-nums">{resultCount}</span>
                                                {' '}result{resultCount !== 1 ? 's' : ''} for &ldquo;{search.trim()}&rdquo;
                                            </p>
                                            <button
                                                type="button"
                                                onClick={() => setSearch('')}
                                                className="text-xs font-medium text-muted-foreground hover:text-foreground shrink-0"
                                            >
                                                Clear
                                            </button>
                                        </div>
                                        {resultCount === 0 ? (
                                            <div className="p-6 text-center text-sm text-muted-foreground">No documents match your search.</div>
                                        ) : (
                                            <div className="divide-y divide-border/40">
                                                {matching_folders.map((folder) => (
                                                    <button
                                                        key={`${folder.matter_id}-${folder.path}`}
                                                        type="button"
                                                        onClick={() => openMatchingFolder(folder.path)}
                                                        className="flex w-full items-center gap-3 px-5 py-2.5 text-left hover:bg-muted/20 transition-colors"
                                                    >
                                                        <Folder className="h-4 w-4 shrink-0 text-[#f59e0b]" />
                                                        <div className="min-w-0 flex-1">
                                                            <p className="truncate text-sm font-medium">{folder.name}</p>
                                                            <p className="truncate text-xs text-muted-foreground">
                                                                {folder.matter_name ?? '—'}
                                                                {folder.path !== folder.name ? ` · ${folder.path}` : ''}
                                                                {' · '}
                                                                {folder.document_count} document{folder.document_count !== 1 ? 's' : ''}
                                                            </p>
                                                        </div>
                                                    </button>
                                                ))}
                                                {matchingDocs.map((doc: any) => (
                                                    <div key={doc.id} className="px-5 py-2.5 flex items-center gap-3 hover:bg-muted/20 transition-colors">
                                                        <Paperclip className="h-4 w-4 text-muted-foreground shrink-0" />
                                                        <div className="flex-1 min-w-0">
                                                            <p className="text-sm font-medium truncate">{doc.name}</p>
                                                            <p className="text-xs text-muted-foreground truncate">
                                                                {doc.matter ? (
                                                                    <Link href={`/matters/${doc.matter.id}`} className="hover:text-primary font-medium" onClick={(e) => e.stopPropagation()}>
                                                                        {doc.matter.name}
                                                                    </Link>
                                                                ) : (
                                                                    '—'
                                                                )}
                                                                {doc.folder ? ` · ${doc.folder}` : ''}
                                                                {' · '}
                                                                {doc.uploadedBy?.full_name ? shortName(doc.uploadedBy.full_name) : '—'} · {formatDateTime(doc.created_at)} · {formatBytes(doc.size_bytes ?? doc.size)}
                                                            </p>
                                                        </div>
                                                        <span className={`hidden sm:inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium shrink-0 ${visibilityBadgeStyles[doc.is_client_visible ? 'success' : 'secondary']}`}>
                                                            {doc.is_client_visible ? 'Client' : 'Internal'}
                                                        </span>
                                                        <div className="flex items-center gap-1 shrink-0">
                                                            <Button variant="ghost" size="icon" className="h-7 w-7" title="View" onClick={() => setViewerDoc(doc)}>
                                                                <Eye className="h-3.5 w-3.5" />
                                                            </Button>
                                                            <Button variant="ghost" size="icon" className="h-7 w-7" title="Download" asChild>
                                                                <a href={`/documents/${doc.id}/download`} download>
                                                                    <Download className="h-3.5 w-3.5" />
                                                                </a>
                                                            </Button>
                                                            {canDeleteDoc && (
                                                            <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive hover:text-destructive" onClick={() => handleDelete(doc)}>
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </Button>
                                                            )}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            }

                            if (activeFolder) {
                                return (
                                    <div>
                                        {/* Breadcrumb */}
                                        <div className="flex items-center gap-2 px-5 py-3 border-b border-border/60 bg-muted/20 sticky top-0 z-10">
                                            <Button variant="ghost" size="sm" onClick={() => setActiveFolder(null)} className="gap-1.5 h-8 rounded-full">
                                                <ArrowLeft className="h-4 w-4" /> All matters
                                            </Button>
                                            {breadcrumbs.map((crumb, i) => (
                                                <span key={crumb.path} className="flex items-center gap-2">
                                                    <span className="text-muted-foreground">/</span>
                                                    <button
                                                        onClick={() => i === breadcrumbs.length - 1 ? undefined : setActiveFolder(crumb.path)}
                                                        className={cn(
                                                            'flex items-center gap-1.5 text-sm font-medium truncate',
                                                            i === breadcrumbs.length - 1 ? 'text-foreground' : 'text-muted-foreground hover:text-foreground',
                                                        )}
                                                    >
                                                        {i === breadcrumbs.length - 1 ? <FolderOpen className="h-4 w-4 text-[#f59e0b]" /> : <Folder className="h-3.5 w-3.5" />}
                                                        {crumb.label}
                                                    </button>
                                                </span>
                                            ))}
                                            <span className="text-xs bg-card border border-border/60 rounded-full px-2 py-0.5 tabular-nums ml-1">{docsInFolder.length} file{docsInFolder.length !== 1 ? 's' : ''}</span>
                                        </div>

                                        {/* Subfolders */}
                                        {subfolders.length > 0 && view === 'grid' && (
                                            <div className="p-4 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3 border-b border-border/40">
                                                {subfolders.map((sf) => (
                                                    <button
                                                        key={sf.fullPath}
                                                        type="button"
                                                        onClick={() => setActiveFolder(sf.fullPath)}
                                                        className="group flex flex-col items-center gap-2 rounded-xl border border-border/60 bg-card hover:bg-muted/40 hover:border-[#f59e0b]/40 hover:shadow-sm p-5 text-center transition-all"
                                                    >
                                                        <Folder className="h-12 w-12 text-[#f59e0b] group-hover:text-[#d97706] transition-colors" />
                                                        <span className="text-sm font-semibold leading-tight line-clamp-2 break-words w-full">{sf.name}</span>
                                                        <span className="text-xs text-muted-foreground tabular-nums">{sf.count} folder{sf.count !== 1 ? 's' : ''}</span>
                                                    </button>
                                                ))}
                                            </div>
                                        )}
                                        {subfolders.length > 0 && view === 'list' && (
                                            <div className="divide-y divide-border/40 border-b border-border/40">
                                                {subfolders.map((sf) => (
                                                    <button
                                                        key={sf.fullPath}
                                                        type="button"
                                                        onClick={() => setActiveFolder(sf.fullPath)}
                                                        className="flex w-full items-center gap-3 px-5 py-2.5 text-left hover:bg-muted/20"
                                                    >
                                                        <Folder className="h-4 w-4 shrink-0 text-[#f59e0b]" />
                                                        <span className="min-w-0 flex-1 truncate text-sm font-medium">{sf.name}</span>
                                                        <span className="text-xs text-muted-foreground tabular-nums">{sf.count} folder{sf.count !== 1 ? 's' : ''}</span>
                                                    </button>
                                                ))}
                                            </div>
                                        )}

                                        {/* Files in this folder */}
                                        {docsInFolder.length === 0 && subfolders.length === 0 ? (
                                            <div className="p-6 text-center text-sm text-muted-foreground">This folder is empty.</div>
                                        ) : (
                                            <div className="divide-y divide-border/40">
                                                {docsInFolder.map((doc: any) => (
                                                    <div key={doc.id} className="px-5 py-2.5 flex items-center gap-3 hover:bg-muted/20 transition-colors">
                                                        <Paperclip className="h-4 w-4 text-muted-foreground shrink-0" />
                                                        <div className="flex-1 min-w-0">
                                                            <p className="text-sm font-medium truncate">{doc.name}</p>
                                                            <p className="text-xs text-muted-foreground truncate">
                                                                {doc.matter ? (
                                                                    <Link href={`/matters/${doc.matter.id}`} className="hover:text-primary font-medium" onClick={(e) => e.stopPropagation()}>
                                                                        {doc.matter.name}
                                                                    </Link>
                                                                ) : (
                                                                    '—'
                                                                )}
                                                                {' · '}
                                                                {doc.uploadedBy?.full_name ? shortName(doc.uploadedBy.full_name) : '—'} · {formatDateTime(doc.created_at)} · {formatBytes(doc.size_bytes ?? doc.size)}
                                                            </p>
                                                        </div>
                                                        <span className={`hidden sm:inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium shrink-0 ${visibilityBadgeStyles[doc.is_client_visible ? 'success' : 'secondary']}`}>
                                                            {doc.is_client_visible ? 'Client' : 'Internal'}
                                                        </span>
                                                        <div className="flex items-center gap-1 shrink-0">
                                                            <Button variant="ghost" size="icon" className="h-7 w-7" title="View" onClick={() => setViewerDoc(doc)}>
                                                                <Eye className="h-3.5 w-3.5" />
                                                            </Button>
                                                            <Button variant="ghost" size="icon" className="h-7 w-7" title="Download" asChild>
                                                                <a href={`/documents/${doc.id}/download`} download>
                                                                    <Download className="h-3.5 w-3.5" />
                                                                </a>
                                                            </Button>
                                                            {canDeleteDoc && (
                                                            <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive hover:text-destructive" onClick={() => handleDelete(doc)}>
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </Button>
                                                            )}
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            }

                            // ── Top-level: show only matter folders ──
                            const folderDetails = (fullPath: string) => {
                                const inFolder = allDocs.filter((doc: any) => {
                                    const folder = doc.folder || doc.matter?.name || '';
                                    return folder === fullPath || folder.startsWith(fullPath + '/');
                                });
                                const matter = inFolder[0]?.matter;
                                const updated = inFolder
                                    .map((doc: any) => doc.updated_at || doc.created_at)
                                    .filter(Boolean)
                                    .sort()
                                    .at(-1);
                                const closed = matter?.status === 'closed' || matter?.status === 'archived';
                                return {
                                    matter,
                                    updated,
                                    closed,
                                    count: inFolder.length,
                                };
                            };

                            if (view === 'list') {
                                return (
                                    <div className="divide-y divide-border/40">
                                        {subfolders.map((sf) => {
                                            const details = folderDetails(sf.fullPath);
                                            return (
                                                <button
                                                    key={sf.fullPath}
                                                    type="button"
                                                    onClick={() => setActiveFolder(sf.fullPath)}
                                                    className="flex w-full items-center gap-3 px-5 py-2.5 text-left hover:bg-muted/20"
                                                >
                                                    <Folder className="h-4 w-4 shrink-0 text-[#f59e0b]" />
                                                    <div className="min-w-0 flex-1">
                                                        <p className="truncate text-sm font-medium">{sf.name}</p>
                                                        <p className="truncate text-xs text-muted-foreground">
                                                            {details.matter?.matter_number ?? '—'}
                                                            {details.updated ? ` · ${formatDate(details.updated)}` : ''}
                                                        </p>
                                                    </div>
                                                    <span className={cn(
                                                        'hidden sm:inline-flex rounded-full border px-2 py-0.5 text-xs font-medium',
                                                        details.closed ? 'border-border bg-muted text-muted-foreground' : 'border-emerald-200 bg-emerald-50 text-emerald-800',
                                                    )}>
                                                        {details.closed ? 'Closed' : 'Active'}
                                                    </span>
                                                    <span className="text-xs text-muted-foreground tabular-nums shrink-0">
                                                        {details.count} file{details.count !== 1 ? 's' : ''}
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                );
                            }

                            return (
                                <div className="p-4 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                                    {subfolders.map((sf) => (
                                        <button
                                            key={sf.fullPath}
                                            type="button"
                                            onClick={() => setActiveFolder(sf.fullPath)}
                                            className="group flex flex-col items-center gap-2 rounded-xl border border-border/60 bg-card hover:bg-muted/40 hover:border-[#f59e0b]/40 hover:shadow-sm p-5 text-center transition-all"
                                        >
                                            <Folder className="h-12 w-12 text-[#f59e0b] group-hover:text-[#d97706] transition-colors" />
                                            <span className="text-sm font-semibold leading-tight line-clamp-2 break-words w-full">{sf.name}</span>
                                            <span className="text-xs text-muted-foreground tabular-nums">{folderDetails(sf.fullPath).count} file{folderDetails(sf.fullPath).count !== 1 ? 's' : ''}</span>
                                        </button>
                                    ))}
                                </div>
                            );
                        })()
                    )}

                    {documents.last_page > 1 && (
                        <div className="flex items-center justify-between px-4 py-3 border-t">
                            <p className="text-sm text-muted-foreground">
                                {documents.from}–{documents.to} of {documents.total}
                            </p>
                            <div className="flex gap-2">
                                {documents.links.map((link, i) => (
                                    link.url ? (
                                        <Link
                                            key={i}
                                            href={link.url}
                                            className={cn(
                                                'px-3 py-1.5 text-xs rounded border transition-colors',
                                                link.active
                                                    ? 'bg-primary text-primary-foreground border-primary'
                                                    : 'hover:bg-muted border-border',
                                            )}
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
                                    ) : (
                                        <span
                                            key={i}
                                            className="px-3 py-1.5 text-xs rounded border border-border text-muted-foreground opacity-50"
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
                                    )
                                ))}
                            </div>
                        </div>
                    )}
                </CardContent>
            </Card>

            {/* Upload Modal */}
            <Dialog open={uploadModalOpen} onOpenChange={setUploadModalOpen}>
                <DialogContent className="max-w-lg w-[95vw] sm:w-full">
                    <DialogHeader>
                        <DialogTitle>Upload Documents</DialogTitle>
                        <DialogDescription>Select a matter, then choose one or more files to upload.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4 min-w-0">
                        <div className="space-y-2 min-w-0">
                            <Label>Matter *</Label>
                            <Combobox
                                options={matterComboboxOptions(matters)}
                                value={uploadMatterId}
                                onChange={setUploadMatterId}
                                placeholder="Search matters…"
                                searchPlaceholder="Type matter name or ref…"
                                emptyText="No matters found."
                                disabled={uploadQueue.total > 0}
                            />
                        </div>
                        <div className="space-y-2 min-w-0">
                            <Label>Folder</Label>
                            <div className="rounded-lg bg-muted/30 border border-border/40 px-3 py-2.5 flex items-start gap-2 text-sm min-w-0">
                                <Folder className="h-4 w-4 text-muted-foreground shrink-0 mt-0.5" />
                                <span className="min-w-0 flex-1 break-words line-clamp-2" title={activeFolder || (uploadMatterId ? (matters.find((m) => m.id === uploadMatterId)?.name || 'General') : 'Select a matter first')}>Default: <span className="font-mono font-medium break-all">{activeFolder || (uploadMatterId ? (matters.find((m) => m.id === uploadMatterId)?.name || 'General') : 'Select a matter first')}</span></span>
                            </div>
                            <Input className="truncate" placeholder="Create subfolder (optional) — e.g. Correspondence" value={uploadFolder} onChange={(e) => setUploadFolder(e.target.value)} disabled={!uploadMatterId || uploadQueue.total > 0} />
                            {(() => {
                                if (!uploadMatterId) return <p className="text-xs text-muted-foreground">Choose a matter to see default folder.</p>;
                                const matterName = matters.find((m) => m.id === uploadMatterId)?.name?.trim() || '';
                                const userFolder = uploadFolder.trim();
                                if (!userFolder && !activeFolder) return <p className="text-xs text-muted-foreground">Leave empty to use default. New names become subfolders inside the matter.</p>;
                                let fullPath: string;
                                if (activeFolder && userFolder && !userFolder.includes('/')) {
                                    fullPath = `${activeFolder}/${userFolder}`;
                                } else if (userFolder) {
                                    fullPath = userFolder;
                                } else {
                                    fullPath = activeFolder || matterName;
                                }
                                const isNew = fullPath !== activeFolder;
                                return isNew
                                    ? <p className="text-xs text-primary font-medium break-all whitespace-normal line-clamp-2" title={fullPath}>Will be created as: <span className="font-mono break-all">{fullPath}</span></p>
                                    : <p className="text-xs text-muted-foreground break-all whitespace-normal line-clamp-2" title={fullPath}>Will save inside <span className="font-mono break-all">{fullPath}</span>.</p>;
                            })()}
                        </div>
                        <label className={cn('flex items-center gap-2', uploadQueue.total > 0 ? 'cursor-not-allowed opacity-60' : 'cursor-pointer')}>
                            <input
                                type="checkbox"
                                className="h-4 w-4 rounded border-border accent-primary"
                                checked={uploadClientVisible}
                                disabled={uploadQueue.total > 0}
                                onChange={(e) => setUploadClientVisible(e.target.checked)}
                            />
                            <span className="text-sm font-medium">Visible to client</span>
                        </label>
                        <div className="space-y-2">
                            <Label>
                                Files * <span className="text-muted-foreground font-normal">(max 100 MB each)</span>
                            </Label>
                            <label
                                className={cn(
                                    'flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-4 py-6 text-center transition-all',
                                    !uploadMatterId
                                        ? 'cursor-not-allowed border-border/40 bg-muted/30 opacity-50'
                                        : 'cursor-pointer border-primary/30 bg-primary/[0.03] hover:border-primary/60 hover:bg-primary/[0.06]',
                                )}
                            >
                                <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-primary/10">
                                    <Upload className="h-5 w-5 text-primary" />
                                </div>
                                <div>
                                    <p className="text-sm font-semibold text-foreground">
                                        {uploadQueue.total > 0 || pendingDocs.length > 0 ? 'Add more files' : 'Click to browse files'}
                                    </p>
                                    <p className="mt-0.5 text-xs text-muted-foreground">or drag and drop</p>
                                </div>
                                <Input
                                    ref={fileRef}
                                    type="file"
                                    multiple
                                    disabled={!uploadMatterId}
                                    onChange={(e) => handleFilesChosen(e.target.files)}
                                    className="hidden"
                                />
                            </label>
                            {!uploadMatterId && (
                                <p className="text-xs text-muted-foreground">Choose a matter first.</p>
                            )}
                        </div>

                        <SuggestedDocumentNames
                            matterNumber={uploadMatterNumber}
                            items={pendingDocs}
                            onChange={setPendingDocs}
                        />

                        <UploadQueueList
                            items={uploadQueue.items}
                            overallProgress={uploadQueue.overallProgress}
                            succeeded={uploadQueue.succeeded}
                            total={uploadQueue.total}
                            isUploading={uploadQueue.isUploading}
                            onRetry={uploadQueue.retry}
                            onRemove={uploadQueue.removeItem}
                        />
                    </div>
                    <DialogFooter>
                        {pendingDocs.length > 0 && (
                            <Button type="button" onClick={uploadNamedDocuments} disabled={uploadQueue.isUploading || !uploadMatterId}>
                                Upload {pendingDocs.length === 1 ? '1 file' : `${pendingDocs.length} files`}
                            </Button>
                        )}
                        <Button variant="outline" onClick={() => setUploadModalOpen(false)} className="gap-2">
                            <X className="h-4 w-4" />
                            {uploadQueue.isUploading ? 'Upload in background' : 'Close'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {/* ── Document Viewer Modal ── */}
            {viewerDoc && (
                <Dialog open={!!viewerDoc} onOpenChange={() => setViewerDoc(null)}>
                    <DialogContent className="max-w-5xl w-full h-[90vh] flex flex-col p-0 gap-0 [&>button]:hidden">
                        <div className="flex items-center justify-between px-5 py-3 border-b shrink-0">
                            <div className="flex items-center gap-2 min-w-0">
                                <Paperclip className="h-4 w-4 text-muted-foreground shrink-0" />
                                <span className="text-sm font-medium truncate">{viewerDoc.name}</span>
                            </div>
                            <div className="flex items-center gap-2 shrink-0 ml-4">
                                <Button variant="outline" size="sm" asChild>
                                    <a href={`/documents/${viewerDoc.id}/download`} download>
                                        <Download className="h-3.5 w-3.5 mr-1" />
                                        Download
                                    </a>
                                </Button>
                                <Button variant="ghost" size="icon" className="h-8 w-8" onClick={() => setViewerDoc(null)}>
                                    <X className="h-4 w-4" />
                                </Button>
                            </div>
                        </div>
                        <div className="flex-1 overflow-hidden bg-muted/20">
                            {viewerDoc.mime_type?.startsWith('image/') ? (
                                <div className="h-full flex items-center justify-center p-6">
                                    <img
                                        src={`/documents/${viewerDoc.id}/view`}
                                        alt={viewerDoc.name}
                                        className="max-h-full max-w-full object-contain rounded shadow"
                                    />
                                </div>
                            ) : viewerDoc.mime_type === 'application/pdf' || !viewerDoc.mime_type ? (
                                <iframe
                                    src={`/documents/${viewerDoc.id}/view`}
                                    title={viewerDoc.name}
                                    className="w-full h-full border-0"
                                />
                            ) : (
                                <div className="h-full flex flex-col items-center justify-center gap-4 text-muted-foreground">
                                    <FileText className="h-16 w-16 text-muted-foreground/30" />
                                    <p className="text-sm">Preview not available for this file type.</p>
                                    <Button variant="outline" size="sm" asChild>
                                        <a href={`/documents/${viewerDoc.id}/download`} download>
                                            <Download className="h-3.5 w-3.5 mr-1" />
                                            Download to view
                                        </a>
                                    </Button>
                                </div>
                            )}
                        </div>
                    </DialogContent>
                </Dialog>
            )}
        </AppLayout>
    );
}
