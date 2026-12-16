import { Head } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { Empty, EmptyDescription, EmptyTitle } from '@/components/ui/empty';
import PublicLayout from '@/layouts/public-layout';
import { formatDay, formatTime } from '@/lib/time';

/** One nightly sync run (M10), as `Admin\ImportRunController` sends it. */
type ImportRun = {
    id: number;
    source: string;
    /** ok, or aborted when the run changed nothing (`error` says why). */
    status: 'ok' | 'aborted';
    /** UTC ISO instants; shown in Lisbon time. */
    startedAt: string;
    finishedAt: string;
    created: number;
    updated: number;
    unchanged: number;
    flagged: number;
    error: string | null;
};

type Props = {
    /** The last 60 runs, newest first. */
    runs: ImportRun[];
};

const COUNTS = [
    ['created', 'Created'],
    ['updated', 'Updated'],
    ['unchanged', 'Unchanged'],
    ['flagged', 'Flagged'],
] as const;

/**
 * Admin: the nightly sync's runs (M10). An aborted run changed nothing; its
 * reason sits under its row.
 */
export default function ImportRuns({ runs }: Props) {
    return (
        <>
            <Head title="Import runs" />
            <div className="mx-auto max-w-4xl py-4">
                <h1
                    id="import-runs-title"
                    className="font-display text-3xl font-extrabold uppercase"
                >
                    Import runs
                </h1>

                {runs.length === 0 ? (
                    <Empty className="mt-6">
                        <EmptyTitle>No runs yet</EmptyTitle>
                        <EmptyDescription>
                            The sync runs every night at 03:30.
                        </EmptyDescription>
                    </Empty>
                ) : (
                    // On phones the table scrolls sideways instead of squeezing; the box can
                    // take keyboard focus so it can be scrolled without a mouse.
                    <div
                        role="region"
                        aria-labelledby="import-runs-title"
                        tabIndex={0}
                        className="mt-6 overflow-x-auto rounded-lg border"
                    >
                        <table className="w-full text-sm">
                            <caption className="sr-only">
                                Nightly sync runs, newest first
                            </caption>
                            <thead className="bg-secondary text-left text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-semibold"
                                    >
                                        Started
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-semibold"
                                    >
                                        Source
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 font-semibold"
                                    >
                                        Status
                                    </th>
                                    {COUNTS.map(([key, label]) => (
                                        <th
                                            key={key}
                                            scope="col"
                                            className="px-3 py-2 text-right font-semibold"
                                        >
                                            {label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {runs.map((run) => (
                                    <tr key={run.id} className="align-top">
                                        <th
                                            scope="row"
                                            className="px-3 py-2 text-left font-normal whitespace-nowrap"
                                        >
                                            <time dateTime={run.startedAt}>
                                                {formatDay(run.startedAt)}{' '}
                                                {formatTime(run.startedAt)}
                                            </time>
                                        </th>
                                        <td className="px-3 py-2">
                                            {run.source}
                                        </td>
                                        <td className="px-3 py-2">
                                            {run.status === 'aborted' ? (
                                                // Outline in the text red: white on red is
                                                // too faint at badge size (design.md).
                                                <Badge
                                                    variant="outline"
                                                    className="border-red-text text-red-text"
                                                >
                                                    Aborted
                                                </Badge>
                                            ) : (
                                                <Badge variant="secondary">
                                                    OK
                                                </Badge>
                                            )}
                                            {run.error !== null && (
                                                <p className="mt-1 max-w-xs text-sm text-foreground">
                                                    {run.error}
                                                </p>
                                            )}
                                        </td>
                                        {COUNTS.map(([key]) => (
                                            <td
                                                key={key}
                                                className="px-3 py-2 text-right tabular-nums"
                                            >
                                                {run[key]}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

ImportRuns.layout = [PublicLayout, {}];
