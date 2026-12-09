import { useQueryClient } from '@tanstack/react-query';
import { Download, FileCheck2, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router-dom';
import { DownloadLink } from '@/components/DownloadLink';
import { Alert, Badge, Button, Card, PageHeader } from '@/components/ui';
import { useToast } from '@/components/toast';
import { ApiError, apiUrl, NetworkError } from '@/lib/api';
import { importProducts, productKeys, type ImportCheck } from './api';

/**
 * Products from a CSV file: download the template, choose the filled file, read the check (every row with its
 * problems in words), then import. The server writes all rows or none, so a half-done import cannot happen.
 */
export function ImportProductsPage() {
    const { t } = useTranslation();
    const toast = useToast();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const fileBox = useRef<HTMLInputElement>(null);
    const [file, setFile] = useState<File | null>(null);
    const [check, setCheck] = useState<ImportCheck | null>(null);
    const [busy, setBusy] = useState<'check' | 'import' | null>(null);
    const [error, setError] = useState<string | null>(null);

    function describe(e: unknown): string {
        if (e instanceof NetworkError) return t('app.no_connection_help');
        if (e instanceof ApiError && e.status === 422) return e.first('file') ?? e.message;
        if (e instanceof ApiError) return e.code ? t(`errors.${e.code}`, { defaultValue: e.message }) : e.message;
        return t('app.error_generic');
    }

    async function run(commit: boolean) {
        if (!file) return;
        setBusy(commit ? 'import' : 'check');
        setError(null);
        try {
            const result = await importProducts(file, commit);
            if (commit) {
                void queryClient.invalidateQueries({ queryKey: productKeys.all });
                toast('success', t('products.import_done', { count: result.imported ?? 0 }));
                navigate('/products');
            } else {
                setCheck(result);
            }
        } catch (e) {
            // A commit refused for row problems brings the rows along: show them like a check.
            if (e instanceof ApiError && e.code === 'import_has_errors' && Array.isArray(e.payload.rows)) {
                const rows = e.payload.rows as ImportCheck['rows'];
                setCheck({ rows, ok: rows.filter((r) => r.status === 'ok').length, errors: rows.filter((r) => r.status === 'error').length });
            }
            setError(describe(e));
        } finally {
            setBusy(null);
        }
    }

    return (
        <div className="flex flex-col gap-4">
            <PageHeader title={t('products.import_title')} subtitle={t('products.import_intro')}>
                <DownloadLink href={apiUrl('/products/import/template')} className="inline-flex min-h-10 items-center gap-2 rounded-lg border border-line bg-white px-4 font-semibold hover:bg-primary-soft/40">
                    <Download className="size-5" aria-hidden />
                    {t('products.import_template')}
                </DownloadLink>
            </PageHeader>

            <Card>
                <ol className="list-decimal space-y-1 pl-5 text-sm text-ink-soft">
                    <li>{t('products.import_step_1')}</li>
                    <li>{t('products.import_step_2')}</li>
                    <li>{t('products.import_step_3')}</li>
                </ol>
                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <label className="flex flex-col gap-1">
                        <span className="text-sm font-medium">{t('products.import_file')}</span>
                        <input
                            ref={fileBox}
                            type="file"
                            accept=".csv,text/csv"
                            onChange={(event) => {
                                setFile(event.target.files?.[0] ?? null);
                                setCheck(null);
                                setError(null);
                            }}
                            className="block min-h-10 rounded-lg border border-line bg-white px-3 py-1.5 text-sm file:mr-3 file:rounded-md file:border-0 file:bg-primary-soft file:px-3 file:py-1.5 file:font-semibold"
                        />
                    </label>
                    <Button variant="secondary" disabled={!file || busy !== null} busy={busy === 'check'} onClick={() => run(false)} icon={<FileCheck2 className="size-5" aria-hidden />}>
                        {t('products.import_check')}
                    </Button>
                    <Button
                        variant="success"
                        disabled={!file || !check || check.errors > 0 || busy !== null}
                        busy={busy === 'import'}
                        onClick={() => run(true)}
                        icon={<Upload className="size-5" aria-hidden />}
                    >
                        {check ? t('products.import_commit', { count: check.ok }) : t('products.import')}
                    </Button>
                </div>
                {error && (
                    <div className="mt-3">
                        <Alert>{error}</Alert>
                    </div>
                )}
            </Card>

            {check && (
                <Card title={check.errors > 0 ? t('products.import_has_errors', { count: check.errors }) : t('products.import_all_ok', { count: check.ok })}>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left text-ink-soft">
                                    <th className="py-1 pr-3">{t('products.import_col_line')}</th>
                                    <th className="py-1 pr-3">{t('products.name')}</th>
                                    <th className="py-1 pr-3">{t('products.import_col_status')}</th>
                                    <th className="py-1">{t('products.import_col_problems')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {check.rows.map((row) => (
                                    <tr key={row.line} className="border-t border-line align-top">
                                        <td className="py-1.5 pr-3 tabular-nums">{row.line}</td>
                                        <td className="py-1.5 pr-3 font-medium">{row.name}</td>
                                        <td className="py-1.5 pr-3">
                                            <Badge tone={row.status === 'ok' ? 'success' : 'danger'}>{row.status === 'ok' ? t('products.import_ok') : t('products.import_error')}</Badge>
                                        </td>
                                        <td className="py-1.5">
                                            {row.problems.length > 0 && (
                                                <ul className="list-disc pl-4 text-danger">
                                                    {row.problems.map((p) => (
                                                        <li key={p}>{p}</li>
                                                    ))}
                                                </ul>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Card>
            )}
        </div>
    );
}
