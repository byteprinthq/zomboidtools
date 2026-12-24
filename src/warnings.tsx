import type { Item, Warning } from './api';
import type { Say } from './words';

/** One sentence for one thing that is wrong. A Workshop number is shown with its title when it is known. */
export function warned(t: Say, warning: Warning, items: Item[]) {
    const named = (id?: string) => {
        const title = items.find((item) => item.id === id)?.title;
        return title ? `${title} (${id})` : (id ?? '');
    };
    const item = ['double_item', 'bad_item', 'not_downloaded', 'item_off'].includes(warning.kind);
    return t(`warnings.${warning.kind}`, { name: item ? named(warning.name) : warning.name, other: warning.kind === 'twice_provided' ? named(warning.other) : (warning.other ?? '') });
}
