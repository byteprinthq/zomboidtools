import { Alert, Button, Card, Input, Select, Switch, toast, useServerPermission, useNavigationBlocker } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useChange, useRead, type Field, type Sandbox as Data } from './api';
import { changes, PRESETS, type Value } from './presets';
import { Ask, Dot, Name, Pending, Quiet, Small } from './ui';
import { exactly, useWords } from './words';
import { sure } from './address';

/** "WaterShutModifier" as "Water shut modifier": the names of the game, made readable. */
export const label = (key: string) => {
    const words = key.replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/([A-Z]+)([A-Z][a-z])/g, '$1 $2').replace(/_/g, ' ');
    return words.charAt(0).toUpperCase() + words.slice(1).replace(/ ([A-Z])(?=[a-z])/g, (_, letter: string) => ` ${letter.toLowerCase()}`);
};

/** Settings at the top of the file, sorted into what people look for. */
const TOPICS: [string, RegExp][] = [
    ['zombies', /zombie|corpse|^Distribution$|Rear|MultiHit/i],
    ['loot', /loot|container|remov|storyloot|keyloot|ExtremeLoot|Rare|Abundant|Common|Insane/i],
    ['time', /day|time|month|year|night|hour|season|climate|fog|rain|temperature|erosion|shut|alarm/i],
    ['nature', /farm|plant|nature|fish|animal|compost|crop|rat|clay|maggot/i],
    ['vehicles', /car|vehicle|gas|fuel|traffic|siren|generator/i],
    ['character', /stats|xp|trait|injur|bone|starter|clothes|nutrition|endregen|poison|muscle|discomfort|wound|player|free|level/i],
];
const topic = (field: Field) => (field.group ? field.group : (TOPICS.find(([, pattern]) => pattern.test(field.key))?.[0] ?? 'other'));
const KNOWN = ['zombies', 'ZombieLore', 'ZombieConfig', 'loot', 'time', 'character', 'MultiplierConfig', 'nature', 'vehicles', 'Map', 'Basement', 'other'];

export function Sandbox() {
    const { t, locale } = useWords();
    const edit = useServerPermission('ext.zomboidtools.sandbox');
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const mayWrite = edit && create && update;
    const query = useRead<Data>('sandbox', 'sandbox');
    const [values, setValues] = useState<Record<string, Value>>({});
    const [search, setSearch] = useState('');
    const [open, setOpen] = useState<string[]>(['zombies']);
    const [review, setReview] = useState(false);
    const [back, setBack] = useState(false);
    const save = useChange('sandbox', (api, next: Record<string, Value>) => api.send<Data>('put', 'sandbox', { values: next, sum: query.data!.sum }), () => {
        setValues({});
        setReview(false);
        toast.success(t('sandbox.saved'));
    });
    const undo = useChange('sandbox', (api, _: void) => api.send<Data>('post', 'sandbox/undo'), () => {
        setValues({});
        setBack(false);
        toast.success(t('sandbox.undone'));
    });

    const data = query.data;
    useNavigationBlocker(() => !!data?.fields?.some((field) => field.path in values && values[field.path] !== field.value), { confirm: sure(t('leave')) });
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    if (!data.found) return <Alert type='info' title={t('sandbox.none')}>{t('sandbox.none_about', { path: data.path })}</Alert>;
    if (!data.readable) return <Alert type='warning' title={t('sandbox.unreadable')}>{t('sandbox.unreadable_about', { path: data.path })}</Alert>;

    const changed = data.fields.filter((field) => field.path in values && values[field.path] !== field.value);
    const needle = search.trim().toLowerCase();
    const shown = data.fields.filter((field) => field.key !== 'VERSION' && (!needle || `${field.key} ${label(field.key)} ${field.help}`.toLowerCase().includes(needle)));
    const groups = [...new Set(shown.map(topic))].sort((a, b) => ((KNOWN.indexOf(a) + 1 || 99) - (KNOWN.indexOf(b) + 1 || 99)) || a.localeCompare(b));
    const said = (field: Field, value: Value) => field.options.find((option) => option.value === value)?.label ?? (typeof value === 'boolean' ? t(value ? 'on' : 'off') : String(value));
    const wrong = (field: Field) => {
        const value = values[field.path];
        if (field.type === 'string' || field.type === 'bool' || value === undefined) return false;
        return typeof value !== 'number' || !Number.isFinite(value) || (field.min !== null && value < field.min) || (field.max !== null && value > field.max);
    };
    const invalid = changed.filter(wrong);

    const one = (field: Field) => {
        const value = values[field.path] ?? field.value;
        const set = (next: Value) => setValues({ ...values, [field.path]: next });
        const id = `zmbtl-f-${field.path}`;
        return (
            <div key={field.path} className='zmbtl-field'>
                <div className='zmbtl-about'>
                    <label htmlFor={field.type === 'bool' ? undefined : id}>
                        {field.path in values && value !== field.value && <Dot tone='warn' />}
                        <bdi dir='ltr'>{label(field.key)}</bdi>
                    </label>
                    {field.help && (
                        <Quiet>
                            <bdi dir='ltr'>{field.help}</bdi>
                        </Quiet>
                    )}
                    {(field.min !== null || field.default !== null) && (
                        <Quiet>
                            {field.min !== null && field.max !== null && t('sandbox.range', { min: field.min, max: field.max })} {field.default !== null && t('sandbox.default', { value: field.default })}
                        </Quiet>
                    )}
                </div>
                <div className='zmbtl-control'>
                    {field.type === 'bool' ? (
                        <Switch checked={value === true} disabled={!mayWrite} onChange={set} aria-label={label(field.key)} />
                    ) : field.options.length && typeof field.value === 'number' && field.options.some((option) => option.value === field.value) ? (
                        <Select id={id} disabled={!mayWrite} value={String(value)} onChange={(next) => set(Number(next))} options={field.options.map((option) => ({ value: String(option.value), label: option.label }))} />
                    ) : (
                        <Input
                            id={id}
                            dir='ltr'
                            disabled={!mayWrite}
                            aria-invalid={wrong(field)}
                            type={field.type === 'string' ? 'text' : 'number'}
                            step={field.type === 'float' ? 'any' : 1}
                            min={field.min ?? undefined}
                            max={field.max ?? undefined}
                            value={String(value)}
                            onChange={(event) => set(field.type === 'string' ? event.target.value : event.target.value === '' ? '' : Number(event.target.value))}
                        />
                    )}
                </div>
            </div>
        );
    };

    return (
        <div className='zmbtl-stack'>
            {mayWrite && (
                <Card title={t('sandbox.presets')}>
                    <div className='zmbtl-presets'>
                        {Object.keys(PRESETS).map((name) => {
                            const would = changes(name, data.fields);
                            return (
                                <button
                                    key={name}
                                    type='button'
                                    disabled={!Object.keys(would).length}
                                    onClick={() => {
                                        setValues({ ...values, ...would });
                                        setReview(true);
                                    }}
                                >
                                    <strong>{t(`presets.${name}`)}</strong>
                                    <span>{t(`presets.${name}_about`)}</span>
                                    <span className='zmbtl-quiet'>{t('sandbox.changes', { count: Object.keys(would).length })}</span>
                                </button>
                            );
                        })}
                    </div>
                </Card>
            )}
            <div className='zmbtl-bar'>
                <Input type='search' aria-label={t('sandbox.search')} placeholder={t('sandbox.search')} value={search} onChange={(event) => setSearch(event.target.value)} />
                {mayWrite && data.history[0] && !changed.length && <Small onClick={() => setBack(true)}>{t('sandbox.undo')}</Small>}
            </div>
            <Quiet>{t('sandbox.from_file')}</Quiet>
            {groups.length === 0 && <Quiet>{t('sandbox.no_match')}</Quiet>}
            {groups.map((group) => {
                const fields = shown.filter((field) => topic(field) === group);
                const wide = !!needle || open.includes(group);
                return (
                    <section key={group} className='zmbtl-group'>
                        <h3>
                            <button type='button' aria-expanded={wide} onClick={() => setOpen(open.includes(group) ? open.filter((x) => x !== group) : [...open, group])}>
                                {KNOWN.includes(group) ? t(`groups.${group}`) : <Name>{label(group)}</Name>}
                                <span className='zmbtl-quiet'>{t('sandbox.settings', { count: fields.length })}</span>
                            </button>
                        </h3>
                        {wide && <div className='zmbtl-fields'>{fields.map(one)}</div>}
                    </section>
                );
            })}
            {changed.length > 0 && !review && (
                <div className='zmbtl-save' role='region' aria-label={t('unsaved')}>
                    <span>{t('sandbox.changes', { count: changed.length })}</span>
                    {invalid.length > 0 && <span className='zmbtl-wrong'>{t('sandbox.invalid', { name: label(invalid[0]!.key) })}</span>}
                    <Small onClick={() => setValues({})}>{t('discard')}</Small>
                    <Button disabled={invalid.length > 0} onClick={() => setReview(true)}>{t('review')}</Button>
                </div>
            )}
            <Ask open={review && changed.length > 0} title={t('sandbox.review_title')} go={t('save')} pending={save.isPending} error={save.error} disabled={invalid.length > 0} onClose={() => { setReview(false); save.reset(); }} onGo={() => save.mutate(Object.fromEntries(changed.map((field) => [field.path, values[field.path]!])))}>
                <ul className='zmbtl-list zmbtl-scroll'>
                    {changed.map((field) => (
                        <li key={field.path}>
                            <span className='zmbtl-grow'>
                                <bdi dir='ltr'>{field.group ? `${label(field.group)}: ${label(field.key)}` : label(field.key)}</bdi>
                            </span>
                            <span className='zmbtl-was'>
                                <bdi>{said(field, field.value)}</bdi>
                            </span>
                            <strong>
                                <bdi>{said(field, values[field.path]!)}</bdi>
                            </strong>
                        </li>
                    ))}
                </ul>
                <Quiet>{t('sandbox.after_restart')}</Quiet>
            </Ask>
            <Ask open={back} title={t('sandbox.undo')} go={t('mods.undo_go')} pending={undo.isPending} error={undo.error} onClose={() => setBack(false)} onGo={() => undo.mutate()}>
                <p>{data.history[0] && t('sandbox.undo_about', { when: exactly(new Date(data.history[0].at * 1000).toISOString(), locale) })}</p>
            </Ask>
        </div>
    );
}
