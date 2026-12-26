import { Alert, Button, Card, Dialog, Input, Switch, TextArea, toast, useServerPermission, useNavigationBlocker } from '@pterodactyl/sdk';
import { ArrowDown, ArrowUp, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useChange, useRead, type Lists, type Looked, type ModsData } from './api';
import { Ask, Diff, Dot, Name, Pending, Quiet, Small } from './ui';
import { warned } from './warnings';
import { exactly, useWords } from './words';
import { sure } from './address';
import { mark } from './mark';

const bare = (mod: string) => mod.replace(/^\\+/, '');
const same = (a: Lists, b: Lists) => JSON.stringify([a.items, a.mods, a.maps]) === JSON.stringify([b.items, b.mods, b.maps]);
const BASE = 'Muldraugh, KY';
const asText = (lists: Lists) => `WorkshopItems=${lists.items.join(';')}\nMods=${lists.mods.join(';')}\nMap=${lists.maps.join(';')}`;
const split = (text: string) => text.split(';').map((one) => one.trim()).filter(Boolean);

/** The three lines of a text, or null when none of them is there. */
function fromText(text: string, now: Lists): Lists | null {
    const line = (key: string) => new RegExp(`^\\s*${key}\\s*=(.*)$`, 'm').exec(text)?.[1];
    const [items, mods, maps] = [line('WorkshopItems'), line('Mods'), line('Map')];
    if (items === undefined && mods === undefined && maps === undefined) return null;
    return { items: items === undefined ? now.items : split(items), mods: mods === undefined ? now.mods : split(mods), maps: maps === undefined ? now.maps : split(maps) };
}

function Order({ title, about, list, onChange, off }: { title: string; about: string; list: string[]; onChange: (next: string[]) => void; off: boolean }) {
    const { t } = useWords();
    const move = (from: number, step: number) => {
        const next = [...list];
        [next[from], next[from + step]] = [next[from + step]!, next[from]!];
        onChange(next);
    };
    return (
        <Card title={title}>
            <Quiet>{about}</Quiet>
            {list.length === 0 ? (
                <Quiet>{t('mods.empty_list')}</Quiet>
            ) : (
                <ol className='zmbtl-order'>
                    {list.map((one, n) => (
                        <li key={`${one}-${n}`}>
                            <span className='zmbtl-number'>{n + 1}</span>
                            <span className='zmbtl-grow'>
                                <Name>{one}</Name>
                            </span>
                            {!off && (
                                <>
                                    <button type='button' className='zmbtl-plain' aria-label={t('mods.up', { name: one })} disabled={n === 0} onClick={() => move(n, -1)}>
                                        <ArrowUp aria-hidden />
                                    </button>
                                    <button type='button' className='zmbtl-plain' aria-label={t('mods.down', { name: one })} disabled={n === list.length - 1} onClick={() => move(n, 1)}>
                                        <ArrowDown aria-hidden />
                                    </button>
                                    <button type='button' className='zmbtl-plain' aria-label={t('mods.take_out', { name: one })} onClick={() => onChange(list.filter((_, at) => at !== n))}>
                                        <X aria-hidden />
                                    </button>
                                </>
                            )}
                        </li>
                    ))}
                </ol>
            )}
        </Card>
    );
}

export function Mods() {
    const { t, locale, problem, dir } = useWords();
    const edit = useServerPermission('ext.zomboidtools.mods');
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const mayWrite = edit && create && update;
    const query = useRead<ModsData>('mods', 'mods');
    const data = query.data;
    const [draft, setDraft] = useState<Lists | null>(null);
    const [paste, setPaste] = useState('');
    const [looked, setLooked] = useState<Looked | null>(null);
    const [picked, setPicked] = useState<Record<string, string[]>>({});
    const [text, setText] = useState<string | null>(null);
    const [review, setReview] = useState(false);
    const [back, setBack] = useState(false);
    // What was read anew replaces the draft only when nothing was changed by hand.
    const [base, setBase] = useState('');
    useEffect(() => {
        if (data?.ini && data.sum !== base) {
            setDraft(data.lists);
            setBase(data.sum);
        }
    }, [data, base]);

    const save = useChange('mods', (api, lists: Lists) => api.send<ModsData>('put', 'mods', { ...lists, sum: data!.sum }), (next) => {
        setDraft(next.lists);
        setBase(next.sum);
        setReview(false);
        toast.success(t('mods.saved'));
    });
    const undo = useChange('mods', (api, _: void) => api.send<ModsData>('post', 'mods/undo'), (next) => {
        setDraft(next.lists);
        setBase(next.sum);
        setBack(false);
        toast.success(t('mods.undone'));
    });
    const look = useChange('look', (api, value: string) => api.send<Looked>('post', 'mods/look', { text: value }), (found) => {
        setLooked(found);
        setPicked(Object.fromEntries(found.items.map((item) => [item.id, item.mods.length === 1 ? item.mods : []])));
    }, false);

    useNavigationBlocker(() => !!data?.ini && !!draft && data.sum === base && JSON.stringify(draft) !== JSON.stringify(data.lists), { confirm: sure(t('leave')) });
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    if (!data.ini) return <Alert type='warning' title={t('mods.no_ini')}>{t('mods.no_ini_about', { path: data.path })}</Alert>;
    if (!draft) return <Pending error={null} again={() => query.refetch()} />;

    const dirty = !same(draft, data.lists);
    const slash = draft.mods.some((mod) => mod.startsWith('\\'));
    const on = (id: string) => draft.mods.some((mod) => bare(mod) === id);
    const toggle = (id: string, maps: string[]) => {
        const was = on(id);
        const mods = was ? draft.mods.filter((mod) => bare(mod) !== id) : [...draft.mods, (slash ? '\\' : '') + id];
        let next = draft.maps;
        // A map mod's map goes in front of the game's own map, and out again with the mod.
        if (maps.length) {
            const rest = next.filter((map) => !maps.includes(map));
            next = was ? rest : [...maps, ...(rest.includes(BASE) ? rest : [...rest, BASE])];
        }
        setDraft({ ...draft, mods, maps: next });
    };
    const addLooked = () => {
        const items = [...new Set([...draft.items, ...looked!.items.filter((item) => !item.unknown).map((item) => item.id)])];
        const mods = [...draft.mods];
        for (const id of Object.values(picked).flat()) if (!mods.some((mod) => bare(mod) === id)) mods.push((slash ? '\\' : '') + id);
        setDraft({ ...draft, items, mods });
        setLooked(null);
        setPaste('');
    };
    const over = data.limit > 0 && draft.items.length > Math.max(data.limit, data.lists.items.length);
    const item = (id: string) => data.items.find((one) => one.id === id);
    const imported = text === null ? null : fromText(text, draft);
    const repairable = !dirty && !same(data.repair, data.lists);

    return (
        <div className='zmbtl-stack'>
            {!data.folder && data.lists.items.length > 0 && <Alert type='info'>{t('mods.no_folder')}</Alert>}
            {data.partial && (
                <Alert type='info'>
                    {t('mods.partial')} <Small onClick={() => query.refetch()}>{t('mods.go_on')}</Small>
                </Alert>
            )}
            {data.steam === false && data.lists.items.length > 0 && <Alert type='info'>{t('mods.steam_away')}</Alert>}
            {data.warnings.length > 0 && (
                <Card title={t('mods.wrong', { count: data.warnings.length })}>
                    <ul className='zmbtl-list'>
                        {data.warnings.map((warning, n) => (
                            <li key={n}>
                                <Dot tone='warn' />
                                <span>{warned(t, warning, data.items)}</span>
                            </li>
                        ))}
                    </ul>
                    {mayWrite && repairable && (
                        <Button
                            onClick={() => {
                                setDraft(data.repair);
                                setReview(true);
                            }}
                        >
                            {t('mods.repair')}
                        </Button>
                    )}
                </Card>
            )}
            {mayWrite && (
                <Card title={t('mods.add')}>
                    <form
                        className='zmbtl-bar'
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (paste.trim()) look.mutate(paste);
                        }}
                    >
                        <Input dir='ltr' aria-label={t('mods.add')} placeholder={t('mods.paste')} value={paste} onChange={(event) => setPaste(event.target.value)} />
                        <Button type='submit' isLoading={look.isPending} disabled={!paste.trim()}>
                            {t('mods.look')}
                        </Button>
                    </form>
                    <Quiet>{t('mods.paste_about')}</Quiet>
                    {!!look.error && <p role='alert' className='zmbtl-wrong'>{problem(look.error)}</p>}
                </Card>
            )}
            <Card title={t('mods.items', { count: draft.items.length })}>
                {data.limit > 0 && <Quiet>{t('mods.limit', { used: draft.items.length, count: data.limit })}</Quiet>}
                {draft.items.length === 0 && <Quiet>{t('mods.none')}</Quiet>}
                <ul className='zmbtl-items'>
                    {draft.items.map((id, n) => {
                        const known = item(id);
                        return (
                            <li key={`${id}-${n}`}>
                                <div className='zmbtl-head'>
                                    <span className='zmbtl-grow'>
                                        <strong>
                                            <Name>{known?.title || id}</Name>
                                        </strong>
                                        <a href={`https://steamcommunity.com/sharedfiles/filedetails/?id=${encodeURIComponent(id)}`} target='_blank' rel='noreferrer noopener' className='zmbtl-quiet zmbtl-link'>
                                            <bdi>{id}</bdi>
                                        </a>
                                    </span>
                                    {known?.outdated && (
                                        <span className='zmbtl-tag'>
                                            <Dot tone='warn' />
                                            {t('mods.outdated')}
                                        </span>
                                    )}
                                    {mayWrite && (
                                        <button
                                            type='button'
                                            className='zmbtl-plain'
                                            aria-label={t('mods.take_out', { name: known?.title || id })}
                                            onClick={() => {
                                                const gone = known?.mods ?? [];
                                                setDraft({
                                                    items: draft.items.filter((_, at) => at !== n),
                                                    mods: draft.mods.filter((mod) => !gone.some((one) => one.id === bare(mod))),
                                                    maps: draft.maps.filter((map) => !gone.some((one) => one.maps.includes(map))),
                                                });
                                            }}
                                        >
                                            <X aria-hidden />
                                        </button>
                                    )}
                                </div>
                                {known?.mods ? (
                                    <div className='zmbtl-picks' role='group' aria-label={t('mods.in_item')}>
                                        {known.mods.length === 0 && <Quiet>{t('mods.no_mod_inside')}</Quiet>}
                                        {known.mods.map((mod) => (
                                            <button key={mod.id} type='button' aria-pressed={on(mod.id)} disabled={!mayWrite} onClick={() => toggle(mod.id, mod.maps)}>
                                                <Name>{mod.id}</Name>
                                                {mod.maps.length > 0 && <span className='zmbtl-quiet'>{t('mods.map')}</span>}
                                            </button>
                                        ))}
                                    </div>
                                ) : (
                                    <>
                                        <Quiet>{t('mods.not_yet')}</Quiet>
                                        {!!known?.said.length && (
                                            <div className='zmbtl-picks'>
                                                {known.said.map((mod) => (
                                                    <button key={mod} type='button' aria-pressed={on(mod)} disabled={!mayWrite} onClick={() => toggle(mod, [])}>
                                                        <Name>{mod}</Name>
                                                        <span className='zmbtl-quiet'>{t('mods.from_text')}</span>
                                                    </button>
                                                ))}
                                            </div>
                                        )}
                                    </>
                                )}
                            </li>
                        );
                    })}
                </ul>
            </Card>
            <div className='zmbtl-two'>
                <Order title={t('mods.load_order')} about={t('mods.load_about')} list={draft.mods} off={!mayWrite} onChange={(mods) => setDraft({ ...draft, mods })} />
                <Order title={t('mods.map_order')} about={t('mods.map_about', { name: BASE })} list={draft.maps} off={!mayWrite} onChange={(maps) => setDraft({ ...draft, maps })} />
            </div>
            {mayWrite && <ModName onAdd={(id) => !on(id) && setDraft({ ...draft, mods: [...draft.mods, (slash ? '\\' : '') + id] })} />}
            {mayWrite && draft.mods.length > 0 && (
                <Switch checked={slash} onChange={(want) => setDraft({ ...draft, mods: draft.mods.map((mod) => (want ? '\\' : '') + bare(mod)) })} label={t('mods.slash')} description={t('mods.slash_about')} controlPosition='end' />
            )}
            <div className='zmbtl-row'>
                <Small onClick={() => setText(asText(draft))}>{t('mods.text')}</Small>
                {mayWrite && data.history[0] && !dirty && <Small onClick={() => setBack(true)}>{t('mods.undo')}</Small>}
                <Small disabled={query.isFetching} onClick={() => query.refetch()}>{t('mods.reread')}</Small>
            </div>
            {dirty && (
                <div className='zmbtl-save' role='region' aria-label={t('unsaved')}>
                    <span>{t('unsaved')}</span>
                    {over && <span className='zmbtl-wrong'>{t('stops.limit', { count: data.limit })}</span>}
                    <Small onClick={() => setDraft(data.lists)}>{t('discard')}</Small>
                    <Button disabled={over} onClick={() => setReview(true)}>{t('review')}</Button>
                </div>
            )}

            <Ask open={review} title={t('mods.review_title')} go={t('save')} pending={save.isPending} error={save.error} onClose={() => { setReview(false); save.reset(); }} onGo={() => save.mutate(draft)}>
                <Diff title={t('mods.items', { count: draft.items.length })} before={data.lists.items} after={draft.items} />
                <Diff title={t('mods.load_order')} before={data.lists.mods} after={draft.mods} />
                <Diff title={t('mods.map_order')} before={data.lists.maps} after={draft.maps} />
                <Quiet>{t('mods.after_restart')}</Quiet>
            </Ask>
            <Ask open={back} title={t('mods.undo')} go={t('mods.undo_go')} pending={undo.isPending} error={undo.error} onClose={() => setBack(false)} onGo={() => undo.mutate()}>
                <p>{data.history[0] && t('mods.undo_about', { when: exactly(new Date(data.history[0].at * 1000).toISOString(), locale) })}</p>
            </Ask>
            <Ask open={looked !== null} title={t(looked?.collection ? 'mods.collection' : 'mods.found')} go={t('mods.put_in')} disabled={!looked?.items.some((one) => !one.unknown)} onClose={() => setLooked(null)} onGo={addLooked}>
                {looked?.steam !== true && <Quiet>{t('mods.steam_away')}</Quiet>}
                <ul className='zmbtl-items zmbtl-scroll'>
                    {looked?.items.map((one) => (
                        <li key={one.id}>
                            <strong>
                                <Name>{one.title || one.id}</Name>
                            </strong>
                            {one.unknown ? (
                                <p className='zmbtl-wrong'>{t('mods.not_ours')}</p>
                            ) : one.mods.length ? (
                                <div className='zmbtl-picks'>
                                    {one.mods.map((mod) => (
                                        <button key={mod} type='button' aria-pressed={picked[one.id]?.includes(mod) ?? false} onClick={() => setPicked({ ...picked, [one.id]: picked[one.id]?.includes(mod) ? picked[one.id]!.filter((x) => x !== mod) : [...(picked[one.id] ?? []), mod] })}>
                                            <Name>{mod}</Name>
                                        </button>
                                    ))}
                                </div>
                            ) : (
                                <Quiet>{t('mods.ids_later')}</Quiet>
                            )}
                        </li>
                    ))}
                </ul>
            </Ask>
            <Dialog hideCloseIcon open={text !== null} title={t('mods.text')} onClose={() => setText(null)}>
                <div ref={mark} className='zmbtl-ask' dir={dir}>
                    <Quiet>{t('mods.text_about')}</Quiet>
                    <TextArea className='zmbtl-code' dir='ltr' rows={8} spellCheck={false} aria-label={t('mods.text')} value={text ?? ''} onChange={(event) => setText(event.target.value)} />
                    {text !== null && !imported && <p className='zmbtl-wrong'>{t('mods.text_wrong')}</p>}
                </div>
                <Dialog.Footer>
                    <Button isSecondary color='grey' className='zmbtl-text' onClick={() => setText(null)}>
                        {t('close')}
                    </Button>
                    <Button isSecondary color='grey' className='zmbtl-text' onClick={() => void navigator.clipboard.writeText(text ?? '').then(() => toast.success(t('mods.copied')))}>
                        {t('mods.copy')}
                    </Button>
                    {mayWrite && (
                        <Button
                            disabled={!imported || same(imported, draft)}
                            onClick={() => {
                                setDraft(imported!);
                                setText(null);
                            }}
                        >
                            {t('mods.take')}
                        </Button>
                    )}
                </Dialog.Footer>
            </Dialog>
        </div>
    );
}

/** A mod id typed by hand, for mods that are not downloaded yet and whose page does not name it. */
function ModName({ onAdd }: { onAdd: (id: string) => void }) {
    const { t } = useWords();
    const [value, setValue] = useState('');
    return (
        <form
            className='zmbtl-bar'
            onSubmit={(event) => {
                event.preventDefault();
                const id = bare(value.trim()).replace(/;/g, '');
                if (id) onAdd(id);
                setValue('');
            }}
        >
            <Input dir='ltr' aria-label={t('mods.by_hand')} placeholder={t('mods.by_hand')} maxLength={100} value={value} onChange={(event) => setValue(event.target.value)} />
            <Button type='submit' isSecondary color='grey' className='zmbtl-text' disabled={!value.trim()}>
                {t('mods.by_hand_go')}
            </Button>
        </form>
    );
}
