import { Link } from '@inertiajs/react';
import { Lock, Download, AlertCircle, ShieldCheck, Printer } from 'lucide-react';
import React, { useState } from 'react';
import { csrfHeaders } from '@/lib/csrf';
import { openForPrinting, printableKind, printFile } from '@/lib/print-file';
import {
    BaseModal,
    ModalSection,
    ModalField,
    ModalPrimaryButton,
    ModalSecondaryButton,
} from './BaseModal';
import { PinInput } from './DocumentPinFields';

type Props = {
    isOpen: boolean;
    onClose: () => void;
    documentId: number | string;
    /** Download one of the document's attached files instead of the main document */
    attachmentId?: number | null;
    /** 'signed' downloads the final copy with every signature stamped on it */
    variant?: 'signed' | null;
    /** An earlier version of the main file (with variant 'signed': the copy signed on that version) */
    revisionId?: number | null;
    onSuccess: (message: string) => void;
    identifier?: string;
    /** 'print' opens the browser's print window (printer, copies, paper size) for the verified file */
    mode?: 'download' | 'print';
};

/**
 * Every download / export asks for the account's 6-digit document PIN (checked by the server, locked after too
 * many wrong tries). Accounts without a PIN are sent to Profile Settings to set one.
 */
export function ExportPasswordModal({ isOpen, onClose, documentId, attachmentId, variant = null, revisionId = null, onSuccess, identifier, mode = 'download' }: Props) {
    const printing = mode === 'print';
    const [pin, setPin] = useState('');
    const [isLoading, setIsLoading] = useState(false);
    // After the PIN check the file is laid out for printing, which takes a moment for long documents
    const [preparing, setPreparing] = useState(false);
    const [error, setError] = useState('');
    const [pinNotSet, setPinNotSet] = useState(false);

    const handleExport = async (e: React.FormEvent) => {
        e.preventDefault();
        setError('');

        if (pin.length !== 6) {
            setError('Enter your 6-digit document PIN.');

            return;
        }

        setIsLoading(true);

        try {
            const response = await fetch(`/documents/${documentId}/export`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    ...csrfHeaders(),
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    pin,
                    ...(variant ? { variant } : {}),
                    ...(printing ? { purpose: 'print' } : {}),
                    ...(revisionId ? { revision_id: revisionId } : !variant && attachmentId ? { attachment_id: attachmentId } : {}),
                }),
            });

            const isJson = (response.headers.get('content-type') || '').includes('application/json');
            const data = isJson ? await response.json() : null;

            if (!response.ok) {
                setPinNotSet(data?.code === 'pin_not_set');
                setError(data?.message || (response.status === 419
                    ? 'Your session expired. Please refresh the page and try again.'
                    : 'Security verification failed. Please check your document PIN.'));

                if (data?.code === 'pin_wrong') {
                    setPin('');
                }

                return;
            }

            // The server streamed the file: open the browser's print window for it, or save it with the name it suggested
            const blob = isJson ? null : await response.blob();
            const disposition = response.headers.get('content-disposition') || '';
            const fileName = decodeURIComponent(disposition.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i)?.[1] || `Document_${identifier || documentId}`);
            const kind = blob && printing ? printableKind(response.headers.get('content-type') || blob.type || '', fileName) : null;
            let printMessage: string | null = null;

            if (blob && kind) {
                setPreparing(true);

                try {
                    await printFile(blob, kind, fileName);
                    printMessage = 'Sent to the print window. The print is recorded in the Audit Trail.';
                } catch {
                    printMessage = openForPrinting(blob)
                        ? 'The document opened in a new tab. Print it from there.'
                        : null;
                } finally {
                    setPreparing(false);
                }
            }

            if (blob && !printMessage) {
                const blobUrl = URL.createObjectURL(blob);
                const link = document.createElement('a');
                link.href = blobUrl;
                link.download = fileName;
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
                URL.revokeObjectURL(blobUrl);
            } else if (data?.url) {
                const link = document.createElement('a');
                link.href = data.url;
                link.target = '_blank';
                link.download = '';
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
            }

            onSuccess(Number(documentId) === 0
                ? 'Export verified. Your list has been downloaded.'
                : printMessage ?? (printing
                    ? 'This file could not be opened for printing, so it was downloaded. Print it from your computer.'
                    : 'Document exported successfully and logged in Audit Trail.'));
            onClose();
            setPin('');
        } catch {
            setError('An unexpected error occurred during verification. Please try again.');
        } finally {
            setIsLoading(false);
        }
    };

    return (
        <BaseModal
            isOpen={isOpen}
            onClose={isLoading ? () => {} : onClose}
            title={printing ? "Print Document" : "Secure Document Export"}
            identifier={identifier}
            description={printing ? "Your document PIN is required before printing official municipal records." : "Your document PIN is required before downloading or exporting official municipal records."}
            icon={<Lock className="h-5 w-5" />}
            maxWidth="max-w-md"
            formProps={{ onSubmit: handleExport }}
            footer={
                <>
                    <ModalSecondaryButton onClick={onClose} disabled={isLoading}>
                        Cancel
                    </ModalSecondaryButton>
                    <ModalPrimaryButton isLoading={isLoading} loadingText={preparing ? 'Preparing print...' : 'Verifying...'}>
                        {printing ? <Printer className="h-4 w-4" /> : <Download className="h-4 w-4" />}
                        {printing ? 'Print Document' : 'Export Document'}
                    </ModalPrimaryButton>
                </>
            }
        >
            <div className="space-y-5">
                <ModalSection
                    title="Security Verification"
                    description="Enter your 6-digit document PIN (not your login password)."
                >
                    <div className="space-y-3">
                        <ModalField
                            label="Document PIN"
                            required
                            error={pinNotSet ? undefined : error}
                        >
                            <PinInput
                                value={pin}
                                onValueChange={setPin}
                                autoComplete="off"
                                aria-label="Document PIN"
                                className="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm outline-none transition-all placeholder:text-slate-400 focus:border-blue-500 focus:ring-2 focus:ring-blue-500/15"
                                required
                                autoFocus
                            />
                        </ModalField>

                        {pinNotSet && (
                            <div role="alert" className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                                <span>
                                    {error}{' '}
                                    <Link href="/profile#document-pin" className="font-semibold text-[#0066cc] underline">Set it in Profile Settings</Link>
                                </span>
                            </div>
                        )}

                        <div className="rounded-xl bg-slate-50 border border-slate-200 p-3 flex items-start gap-2 text-xs text-slate-600">
                            <ShieldCheck className="h-4 w-4 shrink-0 text-blue-600 mt-0.5" />
                            <span>
                                This {printing ? "print" : "export"} event will be permanently recorded in the system Audit Trail with timestamp, document ID, and user identity.
                            </span>
                        </div>
                    </div>
                </ModalSection>
            </div>
        </BaseModal>
    );
}
