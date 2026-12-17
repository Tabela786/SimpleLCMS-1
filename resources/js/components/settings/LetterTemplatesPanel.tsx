import { useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

export interface LetterTemplateCell {
    id: string;
    original_name: string;
    updated_at: string | null;
}

export interface LetterTemplateRow {
    matter_type: string;
    label: string;
    templates: Record<string, LetterTemplateCell | null>;
}

export interface LetterKind {
    key: string;
    label: string;
}

export interface MergeField {
    key: string;
    token: string;
    label: string;
}

interface Props {
    rows: LetterTemplateRow[];
    kinds: LetterKind[];
    mergeFields: MergeField[];
    fromEmail: string;
    fromFallback: string;
}

export default function LetterTemplatesPanel({ rows, kinds, mergeFields, fromEmail, fromFallback }: Props) {
    const form = useForm({ letter_from_email: fromEmail ?? '' });
    const fileRef = useRef<HTMLInputElement>(null);
    const target = useRef<{ kind: string; matterType: string } | null>(null);
    const [removeId, setRemoveId] = useState<string | null>(null);
    const [uploading, setUploading] = useState(false);

    function chooseFile(kind: string, matterType: string) {
        target.current = { kind, matterType };
        fileRef.current?.click();
    }

    function upload(file: File | undefined) {
        const chosen = target.current;
        if (!file || !chosen) return;
        setUploading(true);
        router.post('/settings/letter-templates', {
            kind: chosen.kind,
            matter_type: chosen.matterType,
            file,
        }, {
            forceFormData: true,
            preserveScroll: true,
            onFinish: () => setUploading(false),
        });
    }

    return (
        <div className="max-w-2xl mx-auto space-y-6">
            <Card>
                <CardHeader>
                    <CardTitle>Sending address</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        Client care letters and letters of authority are emailed from this address. If you leave it blank, they are sent from {fromFallback || 'the application mail address'}.
                    </p>
                    <form
                        className="space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.put('/settings/letter-from-email', { preserveScroll: true });
                        }}
                    >
                        <div className="space-y-2">
                            <Label htmlFor="letter_from_email">Email address</Label>
                            <Input
                                id="letter_from_email"
                                type="email"
                                value={form.data.letter_from_email}
                                onChange={(e) => form.setData('letter_from_email', e.target.value)}
                                placeholder="accounts@yourfirm.co.uk"
                            />
                            {form.errors.letter_from_email && <p className="text-xs text-destructive">{form.errors.letter_from_email}</p>}
                        </div>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? 'Saving…' : 'Save sending address'}
                        </Button>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Fields you can use</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        Type each field exactly as shown, including the dollar sign and brackets, as one unbroken piece of text. Do not bold only the middle of a field. Your Word file is used exactly as you upload it. Only these fields are filled in. The wording and layout are not changed.
                    </p>
                    <p className="text-sm text-muted-foreground">
                        Letters stay as Word files. Turning them into PDFs is a later step, because that can change the layout. Electronic signing is also a later step.
                    </p>
                    <ul className="grid gap-2 sm:grid-cols-2">
                        {mergeFields.map((field) => (
                            <li key={field.key} className="text-sm">
                                <span className="font-medium text-foreground">{field.token}</span>
                                <span className="mt-0.5 block text-xs text-muted-foreground">{field.label}</span>
                            </li>
                        ))}
                    </ul>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Your templates</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        Upload one Word file (.docx) for each letter and matter type. Until you do, new matters use a sample that begins “SAMPLE TEMPLATE – replace with your firm’s own template”. That sample is not your firm’s wording. Letters already prepared are left as they are.
                    </p>
                    <div className="divide-y divide-border/60">
                        {rows.map((row) => (
                            <div key={row.matter_type} className="py-3 space-y-3">
                                <p className="text-sm font-semibold text-foreground">{row.label}</p>
                                {kinds.map((kind) => {
                                    const saved = row.templates[kind.key];
                                    return (
                                        <div key={kind.key} className="flex flex-wrap items-center justify-between gap-3">
                                            <div>
                                                <p className="text-sm text-foreground">{kind.label}</p>
                                                <p className="text-xs text-muted-foreground">
                                                    {saved ? saved.original_name : 'Not uploaded. The sample will be used.'}
                                                </p>
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                <Button type="button" size="sm" variant="outline" disabled={uploading} onClick={() => chooseFile(kind.key, row.matter_type)}>
                                                    {saved ? 'Replace' : 'Upload'}
                                                </Button>
                                                {saved && (
                                                    <>
                                                        <Button type="button" size="sm" variant="outline" asChild>
                                                            <a href={`/settings/letter-templates/${saved.id}/download`}>Download</a>
                                                        </Button>
                                                        <Button type="button" size="sm" variant="outline" onClick={() => setRemoveId(saved.id)}>
                                                            Remove
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        ))}
                    </div>
                </CardContent>
            </Card>

            <input
                ref={fileRef}
                type="file"
                accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                className="hidden"
                onChange={(e) => {
                    upload(e.target.files?.[0]);
                    e.target.value = '';
                }}
            />

            <Dialog open={removeId !== null} onOpenChange={(open) => { if (!open) setRemoveId(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Remove this template?</DialogTitle>
                        <DialogDescription>
                            New matters of this type will use the sample until you upload your own file again. Letters already prepared are not changed.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setRemoveId(null)}>Cancel</Button>
                        <Button
                            type="button"
                            onClick={() => {
                                if (!removeId) return;
                                const id = removeId;
                                setRemoveId(null);
                                router.delete(`/settings/letter-templates/${id}`, { preserveScroll: true });
                            }}
                        >
                            Remove
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
