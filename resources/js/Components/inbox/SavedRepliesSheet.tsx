import { confirmDialog } from '@/Components/ui/Dialogs';
import { router } from '@inertiajs/react';
import { BookmarkPlus, MessageSquareQuote, Pencil, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/Components/ui/Button';
import { Sheet } from '@/Components/ui/Sheet';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { useT } from '@/lib/i18n';

export interface SavedReply {
    id: number;
    title: string;
    body: string;
}

export interface SavedReplies {
    items: SavedReply[];
    /** Only the owner deletes them; everyone uses and writes them. */
    canDelete: boolean;
}

type Editing = { id: number | null; title: string; body: string };

/**
 * The team's ready answers: tap one to put it into the reply box. New ones start from what is in the box already, so a
 * good answer written once is saved with two taps.
 */
export function SavedRepliesSheet({ open, onOpenChange, replies, draft, onPick }: { open: boolean; onOpenChange: (open: boolean) => void; replies: SavedReplies; draft: string; onPick: (text: string) => void }) {
    const t = useT();
    const [editing, setEditing] = useState<Editing | null>(null);
    const [errors, setErrors] = useState<Partial<Record<'title' | 'body', string>>>({});
    const [saving, setSaving] = useState(false);

    const close = (next: boolean) => {
        onOpenChange(next);

        if (!next) {
            setEditing(null);
            setErrors({});
        }
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        if (editing === null) {
            return;
        }

        const data = { title: editing.title, body: editing.body };
        const options = {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: () => {
                setEditing(null);
                setErrors({});
            },
            onError: (next: Record<string, string>) => setErrors(next),
        };

        if (editing.id === null) {
            router.post(route('saved-replies.store'), data, options);
        } else {
            router.put(route('saved-replies.update', editing.id), data, options);
        }
    };

    const remove = async (reply: SavedReply) => {
        if (await confirmDialog({ message: t('Delete “:name”?', { name: reply.title }), confirmLabel: t('Delete') })) {
            router.delete(route('saved-replies.destroy', reply.id), { preserveScroll: true, preserveState: true });
        }
    };

    return (
        <Sheet open={open} onOpenChange={close} title={t('Saved replies')} description={t('Tap one to put it into your reply. You can change it before sending.')}>
            {editing !== null ? (
                <form onSubmit={save} className="flex flex-col gap-4" noValidate>
                    <TextField
                        label={t('Name')}
                        value={editing.title}
                        onChange={(event) => setEditing({ ...editing, title: event.target.value })}
                        error={errors.title}
                        placeholder={t('Closed on Sunday')}
                        maxLength={60}
                        autoFocus
                    />
                    <TextArea
                        label={t('Text')}
                        rows={5}
                        value={editing.body}
                        onChange={(event) => setEditing({ ...editing, body: event.target.value })}
                        error={errors.body}
                        placeholder={t('We do not work on Sunday. We will answer you on Monday 😊')}
                        maxLength={1000}
                    />
                    <div className="flex gap-2">
                        <Button type="button" variant="secondary" onClick={() => setEditing(null)} className="flex-1">
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" loading={saving} className="flex-1">
                            {t('Save')}
                        </Button>
                    </div>
                </form>
            ) : (
                <div className="flex flex-col gap-3">
                    {replies.items.length === 0 ? (
                        <div className="flex flex-col items-center gap-2 rounded-xl bg-surface-2/60 px-5 py-6 text-center">
                            <MessageSquareQuote className="size-7 text-fg-3" aria-hidden="true" />
                            <p className="text-callout font-semibold text-fg">{t('No saved replies yet')}</p>
                            <p className="text-footnote text-pretty text-fg-2">{t('Save the answers you type again and again: opening hours, delivery times, how to measure a size.')}</p>
                        </div>
                    ) : (
                        <ul className="flex max-h-[50vh] flex-col gap-2 overflow-y-auto">
                            {replies.items.map((reply) => (
                                <li key={reply.id} className="flex items-stretch gap-1 rounded-xl bg-surface-2/60">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            onPick(reply.body);
                                            close(false);
                                        }}
                                        className="pressable flex min-w-0 flex-1 flex-col gap-0.5 rounded-xl px-4 py-3 text-left hover:bg-surface-2"
                                    >
                                        <span className="truncate text-callout font-semibold text-fg">{reply.title}</span>
                                        <span className="line-clamp-2 text-footnote text-fg-2">{reply.body}</span>
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setEditing({ ...reply })}
                                        aria-label={t('Edit “:name”', { name: reply.title })}
                                        className="hit-area flex w-10 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-surface-2 hover:text-fg"
                                    >
                                        <Pencil className="size-4" aria-hidden="true" />
                                    </button>
                                    {replies.canDelete && (
                                        <button
                                            type="button"
                                            onClick={() => remove(reply)}
                                            aria-label={t('Delete “:name”', { name: reply.title })}
                                            className="hit-area mr-1 flex w-10 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-danger-soft hover:text-danger"
                                        >
                                            <Trash2 className="size-4" aria-hidden="true" />
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <Button variant="secondary" onClick={() => setEditing({ id: null, title: '', body: draft.trim() })} icon={<BookmarkPlus className="size-4.5" />}>
                        {draft.trim() !== '' ? t('Save what I wrote') : t('New saved reply')}
                    </Button>
                </div>
            )}
        </Sheet>
    );
}
