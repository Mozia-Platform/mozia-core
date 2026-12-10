import { Check, Copy, KeyRound, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/ui/button';
import { Modal } from '@/ui/modal';

type Props = {
    open: boolean;
    onClose: () => void;
    secret: string | null;
    secretVersion?: number;
};

/**
 * Shows a freshly minted signing secret exactly once. The secret only exists here, in memory, from
 * the create/rotate API response — it is never a page prop and never fetched again. Closing the
 * modal is the point of no return, which the copy is explicit about.
 */
export function SecretModal({ open, onClose, secret, secretVersion }: Props) {
    const [copied, setCopied] = useState(false);

    async function copy() {
        if (!secret) {
            return;
        }
        try {
            await navigator.clipboard.writeText(secret);
            setCopied(true);
            toast.success('Signing secret copied to clipboard.');
            setTimeout(() => setCopied(false), 2000);
        } catch {
            toast.error(
                'Could not copy. Select the value and copy it manually.',
            );
        }
    }

    return (
        <Modal
            open={open && secret !== null}
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                }
            }}
            title="Save your signing secret"
            description="This is the only time this secret is shown. Store it somewhere safe — you cannot retrieve it again, only rotate to a new one."
        >
            <div className="flex flex-col gap-4">
                <div className="flex items-start gap-3 rounded-lg border border-warning/40 bg-warning-soft/40 p-3 text-sm">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warning" />
                    <p className="text-muted-foreground">
                        Use it to verify the{' '}
                        <code className="font-mono">
                            Mozia-Webhook-Signature
                        </code>{' '}
                        header on every delivery. Once you close this dialog the
                        secret is gone.
                    </p>
                </div>

                <div className="space-y-2">
                    <div className="flex items-center gap-2 text-sm font-semibold">
                        <KeyRound className="size-4 text-muted-foreground" />
                        Signing secret
                        {secretVersion !== undefined && (
                            <span className="text-xs font-normal text-muted-foreground">
                                (version {secretVersion})
                            </span>
                        )}
                    </div>
                    <div className="flex items-center gap-2">
                        <code className="min-w-0 flex-1 truncate rounded-md border bg-muted px-3 py-2 font-mono text-sm">
                            {secret}
                        </code>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            onClick={copy}
                            aria-label="Copy signing secret"
                        >
                            {copied ? (
                                <Check className="size-4 text-success" />
                            ) : (
                                <Copy className="size-4" />
                            )}
                        </Button>
                    </div>
                </div>

                <div className="flex justify-end">
                    <Button type="button" onClick={onClose}>
                        I've saved it
                    </Button>
                </div>
            </div>
        </Modal>
    );
}
