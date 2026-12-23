import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { MergeField } from '@/components/settings/LetterTemplatesPanel';

export interface InvoiceTemplateCell {
    id: string;
    original_name: string;
    updated_at: string | null;
}

interface Props {
    template: InvoiceTemplateCell | null;
    mergeFields: MergeField[];
}

export default function InvoiceTemplatePanel({ template, mergeFields }: Props) {
    const fileRef = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(false);
    const [removeOpen, setRemoveOpen] = useState(false);

    function upload(file: File | undefined) {
        if (!file) return;
        setUploading(true);
        router.post('/settings/letter-templates', {
            kind: 'invoice',
            matter_type: 'default',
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
                    <CardTitle>Invoice Word template</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        Upload one Word file (.docx) for this firm’s invoices. Download PDF stays the built-in layout. Download Word uses this file when it is uploaded.
                    </p>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <p className="text-sm text-foreground">Invoice</p>
                            <p className="text-xs text-muted-foreground">
                                {template ? template.original_name : 'Not uploaded. Invoices download as PDF only.'}
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button type="button" size="sm" variant="outline" disabled={uploading} onClick={() => fileRef.current?.click()}>
                                {template ? 'Replace' : 'Upload'}
                            </Button>
                            {template && (
                                <>
                                    <Button type="button" size="sm" variant="outline" asChild>
                                        <a href={`/settings/letter-templates/${template.id}/download`}>Download</a>
                                    </Button>
                                    <Button type="button" size="sm" variant="outline" onClick={() => setRemoveOpen(true)}>
                                        Remove
                                    </Button>
                                </>
                            )}
                        </div>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Invoice fields you can use</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        Type each field exactly as shown, including the dollar sign and brackets, as one unbroken piece of text. For a table of charges, put {'${item_description}'}, {'${item_quantity}'}, {'${item_rate}'}, {'${item_vat}'} and {'${item_amount}'} in one table row. The invoice fills one row for each line.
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

            <Dialog open={removeOpen} onOpenChange={setRemoveOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Remove this invoice template?</DialogTitle>
                        <DialogDescription>
                            Invoices will still download as PDF. Word download stays hidden until you upload another file.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setRemoveOpen(false)}>Cancel</Button>
                        <Button
                            type="button"
                            onClick={() => {
                                if (!template) return;
                                setRemoveOpen(false);
                                router.delete(`/settings/letter-templates/${template.id}`, { preserveScroll: true });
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
