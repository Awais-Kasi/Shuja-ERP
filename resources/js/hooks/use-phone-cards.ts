import { useEffect } from 'react';

/**
 * Phone cards for list tables. Any `<table data-phone-cards>` shows as stacked
 * cards below 640px (CSS in resources/css/app.css); this hook gives each body /
 * footer cell a `data-label` with its column name, which the CSS prints in
 * front of the value. Mounted once in the app layout.
 *
 * - Labels come from the last header row, by column (colSpan aware). A header
 *   may set its own short label with `<th data-label="…">`.
 * - Screen-reader-only header text (e.g. an action column's "Badlein") is not
 *   used, so such cells — and cells spanning several columns — get no label
 *   and fill the whole card width.
 */
const SELECTOR = 'table[data-phone-cards]';

function headerText(th: HTMLTableCellElement): string {
    const own = th.getAttribute('data-label');

    if (own !== null) {
        return own.trim();
    }

    const copy = th.cloneNode(true) as HTMLElement;
    copy.querySelectorAll('.sr-only').forEach((el) => el.remove());

    return (copy.textContent ?? '').replace(/\s+/g, ' ').trim();
}

function labelTable(table: HTMLTableElement): void {
    const headRow = table.tHead?.rows[table.tHead.rows.length - 1];

    if (!headRow) {
        return;
    }

    // Column index → header text, spreading wide headers over their columns
    // (only the first column of a wide header carries its name).
    const labels: string[] = [];

    for (const th of Array.from(headRow.cells)) {
        const text = headerText(th);
        labels.push(text);

        for (let i = 1; i < th.colSpan; i++) {
            labels.push('');
        }
    }

    const rows = [
        ...Array.from(table.tBodies).flatMap((b) => Array.from(b.rows)),
        ...(table.tFoot ? Array.from(table.tFoot.rows) : []),
    ];

    for (const row of rows) {
        let col = 0;

        for (const cell of Array.from(row.cells)) {
            const label = cell.colSpan > 1 ? '' : (labels[col] ?? '');
            col += cell.colSpan;

            // Only touch the DOM when something changed.
            if (label) {
                if (cell.getAttribute('data-label') !== label) {
                    cell.setAttribute('data-label', label);
                }
            } else if (cell.hasAttribute('data-label')) {
                cell.removeAttribute('data-label');
            }
        }
    }
}

function labelAll(): void {
    document
        .querySelectorAll<HTMLTableElement>(SELECTOR)
        .forEach((table) => labelTable(table));
}

export function usePhoneCards(): void {
    useEffect(() => {
        let frame = 0;

        // Pages re-render often (typing, filters): however many changes come
        // in, label at most once per frame — just before it is painted, so
        // cards never show without their labels. Attribute changes made here
        // are not watched, so this never triggers itself.
        const schedule = () => {
            if (frame === 0) {
                frame = window.requestAnimationFrame(() => {
                    frame = 0;
                    labelAll();
                });
            }
        };

        labelAll();

        const observer = new MutationObserver(schedule);
        observer.observe(document.body, { childList: true, subtree: true });

        return () => {
            observer.disconnect();
            window.cancelAnimationFrame(frame);
        };
    }, []);
}
