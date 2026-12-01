import React from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { Download, Briefcase, Wrench, Users, Banknote } from 'lucide-react';
import Layout from './Layout';
import { NavItem, buttonClass, linkClass } from './types';
import { FormField } from '../../Components/ui/FormField';
import { Button } from '../../Components/ui/Button';
import { ActionIcon } from '../../Components/ui/ActionIcon';

type Report = 'jobs' | 'fundis' | 'clients' | 'value' | 'outcomes' | 'performance';
type Filters = { report: Report; from: string; to: string };
interface Props {
    navigation: NavItem[];
    filters: Filters;
    definitions: Record<Report, { label: string; basis: string; columns: string[] }>;
    summary: { jobs: number; fundis: number; clients: number; reported_value_cents: number };
    timezone: string;
    records: { data: { id: number; cells: string[] }[]; total: number; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null };
}
const inputClass = 'w-full rounded-xl border border-gray-300 bg-white px-3 py-2 focus-visible:outline-2 focus-visible:outline-brand-600';
const currency = new Intl.NumberFormat('en-KE', { style: 'currency', currency: 'KES' });

function FiltersForm({ filters, definitions }: Pick<Props, 'filters' | 'definitions'>) {
    const { data, setData, get, processing, errors } = useForm<Filters>(filters);
    return <form className="my-6 grid items-end gap-4 rounded-3xl bg-white p-5 sm:grid-cols-2 xl:grid-cols-4" onSubmit={event => {
        event.preventDefault();
        get('/admin/reports', { preserveScroll: true });
    }}>
        <FormField label="Report" error={errors.report} required>
            <select value={data.report} onChange={event => setData('report', event.target.value as Report)} className={inputClass}>
                {Object.entries(definitions).map(([key, definition]) => <option key={key} value={key}>{definition.label}</option>)}
            </select>
        </FormField>
        <FormField label="From date" error={errors.from} required><input type="date" value={data.from} onChange={event => setData('from', event.target.value)} className={inputClass} /></FormField>
        <FormField label="To date" error={errors.to} required><input type="date" min={data.from} value={data.to} onChange={event => setData('to', event.target.value)} className={inputClass} /></FormField>
        <Button type="submit" icon="search" loading={processing}>Apply filters</Button>
    </form>;
}

export default function Reports({ navigation, filters, definitions, summary, records, timezone }: Props) {
    const definition = definitions[filters.report];
    const exportUrl = '/admin/reports/export?' + new URLSearchParams(filters).toString();
    const cards = [
        { label: 'Jobs created', value: summary.jobs.toLocaleString(), icon: Briefcase },
        { label: 'Fundi accounts added', value: summary.fundis.toLocaleString(), icon: Wrench },
        { label: 'Client accounts added', value: summary.clients.toLocaleString(), icon: Users },
        { label: 'Reported job value', value: currency.format(summary.reported_value_cents / 100), icon: Banknote },
    ];
    return <Layout navigation={navigation}>
        <Head title="Admin reports" />
        <div className="flex flex-wrap items-center justify-between gap-4">
            <div><h1 className="text-balance text-3xl font-semibold">Reports</h1><p className="mt-2 text-pretty text-gray-600">Explore job outcomes, fundi performance, people and reported work value.</p></div>
            <a href={exportUrl} className={buttonClass}><Download aria-hidden="true" className="mr-2 inline size-4" />Export {definition.label.toLowerCase()} CSV</a>
        </div>
        <FiltersForm key={JSON.stringify(filters)} filters={filters} definitions={definitions} />
        <p className="mb-4 text-sm text-gray-600">Applied period: <strong className="tabular-nums">{filters.from} to {filters.to}</strong>, inclusive. Times use {timezone}.</p>
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            {cards.map(({ label, value, icon: Icon }) => <div key={label} className="min-w-0 rounded-3xl bg-white p-5">
                <div className="flex items-center justify-between gap-3 text-sm text-gray-600"><span>{label}</span><Icon aria-hidden="true" className="size-5 shrink-0" /></div>
                <p className="mt-3 break-words text-2xl font-semibold tabular-nums">{value}</p>
            </div>)}
        </div>
        <p className="mt-3 text-pretty text-sm text-gray-600">Job value is the sum of completion reports submitted during the applied period, including disputed jobs. It is not payment collected or platform revenue.</p>
        <section aria-labelledby="report-title" className="mt-8">
            <h2 id="report-title" className="text-balance text-xl font-semibold">{definition.label}</h2>
            <p id="report-basis" className="mt-2 text-pretty text-sm text-gray-600">{definition.basis} Deleted accounts are excluded from account lists. CSV exports all matching rows.</p>
            <p className="my-4 text-sm text-gray-600 tabular-nums">{records.total.toLocaleString()} matching records</p>
            <div className="overflow-x-auto rounded-3xl border border-gray-100 bg-white" role="region" aria-label={`${definition.label} report table`} tabIndex={0}>
                <table className="w-full text-left text-sm" aria-describedby="report-basis">
                    <caption className="sr-only">{definition.label}, {filters.from} to {filters.to}</caption>
                    <thead className="border-b border-gray-200 bg-gray-50"><tr>{definition.columns.map(column => <th key={column} scope="col" className="px-4 py-3">{column}</th>)}</tr></thead>
                    <tbody>{records.data.map(row => <tr key={row.id} className="border-b border-gray-100 last:border-0">{row.cells.map((cell, index) => <td key={index} className="px-4 py-4 tabular-nums">{cell || '—'}</td>)}</tr>)}</tbody>
                </table>
                {!records.data.length && <div className="p-8 text-center"><p className="text-gray-600">No records in this period. Choose a wider date range above.</p><Link href="/admin/reports" className="mt-3 inline-block text-brand-700 underline">Reset to the last 30 days</Link></div>}
            </div>
            <nav aria-label="Report pagination" className="mt-5 flex flex-wrap items-center justify-between gap-4 text-sm">
                <span className="text-gray-600 tabular-nums">Page {records.current_page} of {records.last_page}</span>
                <div className="flex gap-4">{records.prev_page_url && <Link href={records.prev_page_url} className={linkClass}><ActionIcon name="back" inline />Previous</Link>}{records.next_page_url && <Link href={records.next_page_url} className={linkClass}><ActionIcon name="next" inline />Next</Link>}</div>
            </nav>
        </section>
    </Layout>;
}
