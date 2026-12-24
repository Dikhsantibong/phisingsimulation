import { Head, router } from '@inertiajs/react';
import { Check, Copy, MessageSquareText, Trash2 } from 'lucide-react';
import { useState } from 'react';
import Swal from 'sweetalert2';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { index as campaignsIndex } from '@/routes/campaigns';

type Option = { value: string; label: string };

type Campaign = {
    id: number;
    slug: string;
    title: string;
    theme: string;
    themes: string[];
    theme_label: string;
    is_multi_theme: boolean;
    distribution_mode: string;
    is_active: boolean;
    expires_at: string | null;
    access_code: string | null;
    respondents_count: number;
    public_url: string | null;
    broadcast_message: string | null;
};

type Props = {
    campaigns: Campaign[];
    themes: Option[];
    distributionModes: Option[];
};

export default function CampaignsIndex({
    campaigns,
    themes,
    distributionModes,
}: Props) {
    const [title, setTitle] = useState('');
    const [selectedThemes, setSelectedThemes] = useState<string[]>(
        themes[0] ? [themes[0].value] : [],
    );
    const [distributionMode, setDistributionMode] = useState(
        distributionModes[0]?.value ?? '',
    );
    const [accessCode, setAccessCode] = useState('');
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [copiedKey, setCopiedKey] = useState<string | null>(null);

    const copyToClipboard = async (key: string, text: string) => {
        try {
            await navigator.clipboard.writeText(text);
            setCopiedKey(key);
            window.setTimeout(() => {
                setCopiedKey((current) => (current === key ? null : current));
            }, 2000);
        } catch (error) {
            console.warn('Copy failed', error);
        }
    };

    const toggleTheme = (value: string) => {
        setSelectedThemes((prev) =>
            prev.includes(value)
                ? prev.filter((v) => v !== value)
                : [...prev, value],
        );
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();

        if (selectedThemes.length === 0) {
            setErrors({ themes: 'Pilih minimal satu tema.' });

            return;
        }

        setProcessing(true);
        setErrors({});

        router.post(
            campaignsIndex.url(),
            {
                title,
                themes: selectedThemes,
                distribution_mode: distributionMode,
                access_code: accessCode || null,
            },
            {
                onError: (err) => setErrors(err as Record<string, string>),
                onSuccess: () => {
                    setTitle('');
                    setAccessCode('');
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    const destroy = (campaign: Campaign) => {
        const isDark = document.documentElement.classList.contains('dark');

        Swal.fire({
            title: 'Hapus Tema?',
            text: 'Responden yang sudah ada tidak terhapus, hanya ditautkan menjadi tanpa tema.',
            icon: 'warning',
            showCancelButton: true,
            background: isDark ? '#18181b' : '#ffffff',
            color: isDark ? '#f8fafc' : '#0f172a',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: isDark ? '#334155' : '#64748b',
            confirmButtonText: 'Ya, Hapus',
            cancelButtonText: 'Batal',
        }).then((res) => {
            if (res.isConfirmed) {
                router.delete(`/campaigns/${campaign.id}`);
            }
        });
    };

    return (
        <>
            <Head title="Tema Simulasi" />
            <div className="mx-auto flex w-full max-w-4xl flex-col gap-4 p-4">
                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Buat Tema Baru
                        </CardTitle>
                        <CardDescription>
                            Tema "Link Publik" bisa disebar lewat satu tautan
                            tanpa perlu email/no. WA responden. Tema
                            "Email/WA Manual" dipakai saat kirim simulasi ke
                            daftar responden yang sudah diketahui kontaknya.
                            Pilih lebih dari satu jenis tema agar setiap
                            responden mendapat jenis tema yang diacak secara
                            individual, bukan jenis tema yang sama untuk
                            semua orang.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={submit}
                            className="grid gap-4 sm:grid-cols-2"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="title">Judul Tema</Label>
                                <Input
                                    id="title"
                                    value={title}
                                    onChange={(e) => setTitle(e.target.value)}
                                    placeholder="Contoh: Gelombang 1 - Kelas XII"
                                    required
                                />
                                {errors['title'] && (
                                    <p className="text-sm text-red-600 dark:text-red-400">
                                        {errors['title']}
                                    </p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label>Jenis Tema</Label>
                                <div className="flex flex-col gap-2 rounded-md border border-input px-3 py-2">
                                    {themes.map((t) => (
                                        <label
                                            key={t.value}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={selectedThemes.includes(
                                                    t.value,
                                                )}
                                                onChange={() =>
                                                    toggleTheme(t.value)
                                                }
                                                className="size-4"
                                            />
                                            {t.label}
                                        </label>
                                    ))}
                                </div>
                                {selectedThemes.length > 1 && (
                                    <p className="text-xs text-muted-foreground">
                                        {selectedThemes.length} jenis tema
                                        dipilih — tiap responden akan diberi
                                        salah satunya secara acak.
                                    </p>
                                )}
                                {errors['themes'] && (
                                    <p className="text-sm text-red-600 dark:text-red-400">
                                        {errors['themes']}
                                    </p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="distribution_mode">
                                    Mode Distribusi
                                </Label>
                                <select
                                    id="distribution_mode"
                                    value={distributionMode}
                                    onChange={(e) =>
                                        setDistributionMode(e.target.value)
                                    }
                                    className="rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus-visible:ring-1 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    {distributionModes.map((m) => (
                                        <option key={m.value} value={m.value}>
                                            {m.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="access_code">
                                    Kode Akses (opsional, untuk Link Publik)
                                </Label>
                                <Input
                                    id="access_code"
                                    value={accessCode}
                                    onChange={(e) =>
                                        setAccessCode(e.target.value)
                                    }
                                    placeholder="Kosongkan jika tidak perlu"
                                />
                            </div>

                            <div className="sm:col-span-2">
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner className="mr-2" />}
                                    Buat Tema
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Daftar Tema
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-3">
                        {campaigns.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                Belum ada tema.
                            </p>
                        )}

                        {campaigns.map((c) => (
                            <div
                                key={c.id}
                                className="flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium">
                                            {c.title}
                                        </span>
                                        <Badge variant="secondary">
                                            {c.theme_label}
                                        </Badge>
                                        <Badge
                                            variant={
                                                c.is_active
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                        >
                                            {c.is_active ? 'Aktif' : 'Nonaktif'}
                                        </Badge>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {c.respondents_count} responden
                                        {c.access_code && ' · kode akses aktif'}
                                    </p>
                                    {c.public_url && (
                                        <div className="flex items-center gap-2 text-xs">
                                            <code className="rounded bg-muted px-2 py-1">
                                                {c.public_url}
                                            </code>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    copyToClipboard(
                                                        `link-${c.id}`,
                                                        c.public_url as string,
                                                    )
                                                }
                                                className={cn(
                                                    'inline-flex items-center gap-1 transition-colors',
                                                    copiedKey ===
                                                        `link-${c.id}`
                                                        ? 'text-green-600 dark:text-green-500'
                                                        : 'text-muted-foreground hover:text-foreground',
                                                )}
                                                title="Salin tautan"
                                            >
                                                {copiedKey ===
                                                `link-${c.id}` ? (
                                                    <Check className="size-3.5" />
                                                ) : (
                                                    <Copy className="size-3.5" />
                                                )}
                                                {copiedKey ===
                                                    `link-${c.id}` && (
                                                    <span className="text-[11px] font-medium">
                                                        Tersalin!
                                                    </span>
                                                )}
                                            </button>
                                            {c.broadcast_message && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        copyToClipboard(
                                                            `message-${c.id}`,
                                                            c.broadcast_message as string,
                                                        )
                                                    }
                                                    className={cn(
                                                        'inline-flex items-center gap-1 transition-colors',
                                                        copiedKey ===
                                                            `message-${c.id}`
                                                            ? 'text-green-600 dark:text-green-500'
                                                            : 'text-muted-foreground hover:text-foreground',
                                                    )}
                                                    title="Salin pesan WA/broadcast siap kirim (link sudah termasuk)"
                                                >
                                                    {copiedKey ===
                                                    `message-${c.id}` ? (
                                                        <Check className="size-3.5" />
                                                    ) : (
                                                        <MessageSquareText className="size-3.5" />
                                                    )}
                                                    {copiedKey ===
                                                    `message-${c.id}`
                                                        ? 'Tersalin!'
                                                        : 'Salin Pesan'}
                                                </button>
                                            )}
                                        </div>
                                    )}
                                </div>

                                <div className="flex items-center gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            router.put(
                                                `/campaigns/${c.id}/toggle-active`,
                                            )
                                        }
                                    >
                                        {c.is_active
                                            ? 'Nonaktifkan'
                                            : 'Aktifkan'}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="text-red-500 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/50"
                                        onClick={() => destroy(c)}
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

CampaignsIndex.layout = {
    breadcrumbs: [{ title: 'Tema', href: campaignsIndex() }],
};
