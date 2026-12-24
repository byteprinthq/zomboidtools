import { Alert, Button, Card, toast, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useRef, useState } from 'react';
import { useApi, useChange, useRead, type WorldData } from './api';
import { Ask, Dot, Name, Pending, Quiet, Small } from './ui';
import { exactly, listed, useWords } from './words';

export function World() {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const remove = useServerPermission('file.delete');
    const stop = useServerPermission('control.stop');
    const mayWrite = create && update;
    const [busy, setBusy] = useState(false);
    const query = useRead<WorldData>('world', 'world', { every: busy ? 2000 : 6000 });
    const last = useRef<'reset' | 'back'>('reset');
    const [picked, setPicked] = useState<string[]>([]);
    const [asked, setAsked] = useState<{ kind: 'reset' } | { kind: 'stop' } | { kind: 'back' | 'forget'; id: string } | null>(null);
    const reset = useChange('world', (a, parts: string[]) => a.send<WorldData>('post', 'world/reset', { parts }), () => {
        setAsked(null);
        setPicked([]);
    });
    const back = useChange('world', (a, id: string) => a.send<WorldData>('post', `world/copies/${id}`), () => {
        setAsked(null);
    });
    const resume = useChange('world', (a, how: 'post' | 'delete') => a.send<WorldData>(how, 'world/move'), () => {});
    const forget = useChange('world', (a, id: string) => a.send<WorldData>('delete', `world/copies/${id}`), () => {
        setAsked(null);
        toast.success(t('world.forgotten'));
    });

    const data = query.data;
    const move = data?.move ?? null;
    const halted = !!move && (move.why !== null || move.stalled);
    // Asked more often while files are moving, and told once when they are done.
    useEffect(() => {
        if (data && busy && !data.move) toast.success(t(last.current === 'back' ? 'world.back_done' : 'world.done'));
        if (data?.move) last.current = data.move.kind;
        if (data) setBusy(!!data.move && data.move.why === null);
    }, [data]);
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const off = data.state === 'offline';
    const there = data.parts.filter((part) => part.count > 0);
    const chosen = there.filter((part) => picked.includes(part.id) && !(picked.includes('world') && !['world', 'accounts'].includes(part.id)));
    const toggle = (id: string) => setPicked(picked.includes(id) ? picked.filter((one) => one !== id) : [...picked, id]);
    const what = (ids: string[]) => listed(ids.map((id) => t(`world.part.${id}`)), locale);

    return (
        <div className='zmbtl-stack'>
            {move && (
                <div className='zmbtl-moving' aria-live='polite'>
                    <Alert type={halted ? 'danger' : 'info'} title={t(halted ? (move.kind === 'back' ? 'world.unfinished_back' : 'world.unfinished') : 'world.moving', { done: move.done, total: move.total })}>
                        <progress value={move.done} max={Math.max(1, move.total)} aria-label={t('world.moving', { done: move.done, total: move.total })} />
                        <p>{t(move.why === 'running' ? 'world.why_running' : move.why === 'node' ? 'world.why_node' : move.why === 'stuck' ? 'world.why_stuck' : move.why === 'in_way' ? 'world.why_in_way' : move.why === 'folder' ? 'world.why_folder' : move.stalled ? 'world.why_stalled' : 'world.moving_about')}</p>
                        {halted && mayWrite && remove && (
                            <span className='zmbtl-picks'>
                                <Button className='zmbtl-text' disabled={!off} isLoading={resume.isPending} onClick={() => resume.mutate('post')}>{t(move.why === 'in_way' ? 'world.set_aside' : 'world.continue')}</Button>
                                {move.kind === 'reset' && <Button isSecondary color='grey' className='zmbtl-text' disabled={!off || resume.isPending} onClick={() => resume.mutate('delete')}>{t('world.undo_move')}</Button>}
                            </span>
                        )}
                        {!!resume.error && <p role='alert' className='zmbtl-wrong'>{problem(resume.error)}</p>}
                    </Alert>
                </div>
            )}
            {!off && (
                <Alert type='warning' title={t('world.running')}>
                    {stop && (
                        <Button color='red' isSecondary className='zmbtl-text' disabled={data.state === 'stopping'} onClick={() => setAsked({ kind: 'stop' })}>
                            {t('world.stop')}
                        </Button>
                    )}
                </Alert>
            )}
            <Card title={t('world.reset')}>
                <Quiet>{t('world.about')}</Quiet>
                {there.length === 0 ? (
                    <Quiet>
                        {t('world.none')} <Name>{data.folder}</Name>
                    </Quiet>
                ) : (
                    <div className='zmbtl-presets' role='group' aria-label={t('world.reset')}>
                        {there.map((part) => (
                            <button key={part.id} type='button' aria-pressed={picked.includes(part.id)} disabled={!mayWrite || (picked.includes('world') && !['world', 'accounts'].includes(part.id))} onClick={() => toggle(part.id)}>
                                <strong>{t(`world.part.${part.id}`)}</strong>
                                <span>{t(`world.part_about.${part.id}`)}</span>
                            </button>
                        ))}
                    </div>
                )}
                {mayWrite && there.length > 0 && (
                    <Button color='red' disabled={!off || chosen.length === 0 || !!move} onClick={() => { reset.reset(); setAsked({ kind: 'reset' }); }}>
                        {t('world.go')}
                    </Button>
                )}
            </Card>
            <Card title={t('world.copies')}>
                {data.copies.length === 0 ? (
                    <Quiet>{t('world.no_copies')}</Quiet>
                ) : (
                    <ul className='zmbtl-list'>
                        {data.copies.map((copy) => (
                            <li key={copy.id}>
                                <span className='zmbtl-grow'>
                                    {exactly(new Date(copy.at * 1000).toISOString(), locale)}
                                    <Quiet>{copy.damaged ? t('world.damaged') : what(copy.parts)}</Quiet>
                                </span>
                                {mayWrite && remove && (
                                    <>
                                        <Small disabled={!off || !!move} onClick={() => { back.reset(); setAsked({ kind: 'back', id: copy.id }); }}>{t('world.back')}</Small>
                                        <Small disabled={move?.copy === copy.id} onClick={() => { forget.reset(); setAsked({ kind: 'forget', id: copy.id }); }}>{t('world.forget')}</Small>
                                    </>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                <Quiet>{t('world.disk')}</Quiet>
            </Card>
            <Ask
                open={asked?.kind === 'stop'}
                title={t('world.stop_ask')}
                go={t('world.stop')}
                danger
                onClose={() => setAsked(null)}
                onGo={() => {
                    setAsked(null);
                    void api.power('stop').then(() => query.refetch(), (error) => toast.error(problem(error)));
                }}
            >
                <Quiet>{t('world.stop_about')}</Quiet>
            </Ask>
            <Ask open={asked?.kind === 'reset'} title={t('world.ask')} go={t('world.go')} danger pending={reset.isPending} error={reset.error} onClose={() => setAsked(null)} onGo={() => reset.mutate(chosen.map((part) => part.id))}>
                <ul className='zmbtl-list zmbtl-scroll'>
                    {chosen.map((part) => (
                        <li key={part.id}>
                            <Dot tone='warn' />
                            <span className='zmbtl-grow'>
                                {t(`world.part.${part.id}`)}
                                <Quiet>
                                    <bdi dir='ltr'>{part.names.slice(0, 8).join(', ')}{part.count > 8 ? ` +${part.count - 8}` : ''}</bdi>
                                </Quiet>
                            </span>
                        </li>
                    ))}
                </ul>
                <Quiet>{t('world.ask_about')}</Quiet>
            </Ask>
            <Ask open={asked?.kind === 'back'} title={t('world.back')} go={t('world.back')} pending={back.isPending} error={back.error} onClose={() => setAsked(null)} onGo={() => asked?.kind === 'back' && back.mutate(asked.id)}>
                <p>{t('world.back_about')}</p>
            </Ask>
            <Ask open={asked?.kind === 'forget'} title={t('world.forget')} go={t('world.forget')} danger pending={forget.isPending} error={forget.error} onClose={() => setAsked(null)} onGo={() => asked?.kind === 'forget' && forget.mutate(asked.id)}>
                <p>{t('world.forget_about')}</p>
            </Ask>
        </div>
    );
}
