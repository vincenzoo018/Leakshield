import { Head, router } from '@inertiajs/react';
import { Loader2, Pencil } from 'lucide-react';
import { useState } from 'react';
import LeakShieldLayout, { useLeakShieldCan } from '@/components/leakshield/LeakShieldLayout';
import { Field, Toggle, fieldStyles } from '@/components/leakshield/ui';
import { BaseModal } from '@/components/trackngo/BaseModal';
import { Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import type { DetectorRow } from '@/lib/leakshield';
import { METHOD_LABEL } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Props = {
    detectors: DetectorRow[];
    categories: Record<string, string>;
    methods: Record<string, string>;
};

export default function LeakShieldDetectors({ detectors, categories, methods }: Props) {
    const can = useLeakShieldCan();
    const manage = can['rules.manage'];
    const [editing, setEditing] = useState<DetectorRow | null>(null);

    const groups = Object.keys(categories)
        .map((key) => ({ key, label: categories[key], items: detectors.filter((d) => d.category === key) }))
        .filter((g) => g.items.length > 0);

    const toggle = (d: DetectorRow) =>
        router.put(`/leakshield/rules/${d.id}`, { is_enabled: !d.is_enabled, min_score: d.min_score, context_words: d.context_words }, { preserveScroll: true });

    return (
        <LeakShieldLayout
            title="Detection Rules"
            description={
                <>
                    What Presidio looks for. Pattern rules use regular expressions (card numbers also pass the Luhn check); names, places and dates come from spaCy named-entity
                    recognition. A context word just before a value raises its confidence, so a bare number is not reported but “TIN: 123-456-789” is.
                    {manage ? '' : ' Defined by the Data Protection Officer.'}
                </>
            }
        >
            <Head title="Detection Rules" />

            <div className="grid gap-3 sm:grid-cols-3">
                {Object.entries(methods).map(([key, label]) => (
                    <div key={key} className="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600 shadow-xs">
                        <p className="text-[13px] font-semibold text-slate-900">{label}</p>
                        <p className="mt-0.5">
                            {key === 'ner' && 'spaCy model through Presidio’s SpacyRecognizer: person names, locations, dates.'}
                            {key === 'pattern' && 'Regular expressions with context words: TIN, SSS, PhilHealth and student ID numbers, mobile numbers, birth dates, emails.'}
                            {key === 'checksum' && 'A card-number pattern that must also pass the Luhn checksum before it is flagged.'}
                        </p>
                    </div>
                ))}
            </div>

            {groups.map((group) => (
                <Panel key={group.key} title={group.label}>
                    <div className="overflow-x-auto">
                        <table className={tableStyles.table}>
                            <thead className={tableStyles.head}>
                                <tr>
                                    <th className={tableStyles.th}>Data type</th>
                                    <th className={tableStyles.th}>Detection</th>
                                    <th className={`${tableStyles.th} text-right`}>Min. confidence</th>
                                    <th className={tableStyles.th}>Context words</th>
                                    <th className={tableStyles.th}>On</th>
                                    {manage && <th className={tableStyles.th} />}
                                </tr>
                            </thead>
                            <tbody>
                                {group.items.map((d) => (
                                    <tr key={d.id} className={cn(tableStyles.row, !d.is_enabled && 'opacity-60')}>
                                        <td className={`${tableStyles.td} max-w-[360px]`}>
                                            <p className="font-medium text-slate-900">{d.label}</p>
                                            <p className="font-mono text-[11px] text-slate-500">{d.entity_type}</p>
                                            {d.description && <p className="mt-0.5 text-xs text-slate-500">{d.description}</p>}
                                        </td>
                                        <td className={`${tableStyles.td} whitespace-nowrap`}>{METHOD_LABEL[d.method]}</td>
                                        <td className={`${tableStyles.td} text-right tabular-nums`}>{Math.round(d.min_score * 100)}%</td>
                                        <td className={`${tableStyles.td} max-w-[260px]`}>
                                            {d.supports_context ? (
                                                <div className="flex flex-wrap gap-1">
                                                    {d.context_words.length ? (
                                                        d.context_words.map((w) => (
                                                            <span key={w} className="rounded bg-teal-50 px-1.5 py-0.5 font-mono text-[11px] text-teal-800">
                                                                {w}
                                                            </span>
                                                        ))
                                                    ) : (
                                                        <span className="text-xs text-slate-400">none</span>
                                                    )}
                                                </div>
                                            ) : (
                                                <span className="text-xs text-slate-400">{d.method === 'ner' ? 'NER model' : 'not used'}</span>
                                            )}
                                        </td>
                                        <td className={tableStyles.td}>
                                            <Toggle checked={d.is_enabled} onChange={() => toggle(d)} label={`Detect ${d.label}`} disabled={!manage} />
                                        </td>
                                        {manage && (
                                            <td className={`${tableStyles.td} text-right whitespace-nowrap`}>
                                                <button type="button" onClick={() => setEditing(d)} className={buttonStyles.ghost}>
                                                    <Pencil className="h-3.5 w-3.5" /> Edit
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            ))}

            {editing && <DetectorModal detector={editing} onClose={() => setEditing(null)} />}
        </LeakShieldLayout>
    );
}
function DetectorModal({ detector, onClose }: { detector: DetectorRow; onClose: () => void }) {
    const [enabled, setEnabled] = useState(detector.is_enabled);
    const [score, setScore] = useState(detector.min_score);
    const [words, setWords] = useState(detector.context_words.join(', '));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const save = () => {
        setSaving(true);
        router.put(`/leakshield/rules/${detector.id}`, { is_enabled: enabled, min_score: score, context_words: splitWords(words) }, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: onClose,
            onFinish: () => setSaving(false),
        });
    };

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title={detector.label}
            identifier={detector.entity_type}
            description={detector.description ?? undefined}
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" onClick={save} disabled={saving} className={buttonStyles.primary}>
                        {saving && <Loader2 className="h-4 w-4 animate-spin" />}
                        Save rule
                    </button>
                </>
            }
        >
            <label className="flex items-center justify-between gap-3 text-[13px] font-medium text-slate-800">
                Detect this data type
                <Toggle checked={enabled} onChange={setEnabled} label="Detect this data type" />
            </label>
            <Field label={`Minimum confidence: ${Math.round(score * 100)}%`} error={errors.min_score} hint="Findings below this confidence are ignored. Higher means fewer false alarms but more misses.">
                <input type="range" min={0.1} max={1} step={0.05} value={score} onChange={(e) => setScore(Number(e.target.value))} className="w-full accent-[#0066cc]" />
            </Field>
            {detector.supports_context && (
                <Field
                    label="Context words"
                    error={errors.context_words ?? Object.entries(errors).find(([k]) => k.startsWith('context_words.'))?.[1]}
                    hint="Single lower-case words, separated by commas. Presidio raises the confidence when one appears within five words before a value."
                >
                    <textarea rows={3} value={words} onChange={(e) => setWords(e.target.value)} className={fieldStyles.textarea} />
                </Field>
            )}
        </BaseModal>
    );
}

const splitWords = (words: string) =>
    words
        .split(/[,\n]/)
        .map((w) => w.trim().toLowerCase())
        .filter(Boolean);
