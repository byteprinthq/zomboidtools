import { Alert, Button, Card, toast, useServerPermission } from '@pterodactyl/sdk';
import type { ModsData, Overview as Data } from './api';
import { useApi, useChange, useRead } from './api';
import type { Go } from './Page';
import { Dot, Name, Pending, Quiet, Small } from './ui';
import { warned } from './warnings';
import { ago, day, exactly, listed, useWords } from './words';

export function Overview({ go }: { go: Go }) {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const console = useServerPermission('control.console');
    const files = useServerPermission('file.read');
    const reads = useServerPermission('file.read-content');
    const mayRestart = useServerPermission('ext.zomboidtools.restart') && console;
    const overview = useRead<Data>('overview', 'overview', { every: 20_000 });
    const mods = useRead<ModsData>('mods', 'mods', { enabled: files && reads });
    const running = overview.data?.state === 'running';
    const online = useRead<{ players: string[] }>('online', 'people/online', { enabled: running && console });
    const cancel = useChange('overview', async (a, _: void) => {
        const restart = await a.send<Data['restart']>('delete', 'restart');
        return { ...overview.data!, restart };
    }, () => toast.success(t('restarts.called_off')));

    if (!overview.data) return <Pending error={overview.error} again={() => overview.refetch()} />;
    const data = overview.data;
    const found = mods.data?.ini ? mods.data : null;
    const outdated = found?.items.filter((item) => item.outdated) ?? [];
    const warnings = found?.warnings ?? [];
    const todo = warnings.length + outdated.length + (data.ini === false ? 1 : 0);
    const state = ['running', 'offline', 'starting', 'stopping'].includes(data.state) ? data.state : 'offline';

    return (
        <div className='zmbtl-stack'>
            {data.move && (
                <Alert type='warning' title={t(data.move.why !== null || data.move.stalled ? (data.move.kind === 'back' ? 'world.unfinished_back' : 'world.unfinished') : 'world.moving', { done: data.move.done, total: data.move.total })}>
                    <Small onClick={() => go('world')}>{t('tabs.world')}</Small>
                </Alert>
            )}
            {data.restart.at !== null && (
                <Alert type='warning' title={t(data.restart.reason === 'mods' ? 'restarts.coming_mods' : 'restarts.coming', { time: exactly(new Date(data.restart.at * 1000).toISOString(), locale) })}>
                    {mayRestart && (
                        <Button isSecondary color='grey' className='zmbtl-text' isLoading={cancel.isPending} onClick={() => cancel.mutate()}>
                            {t('restarts.call_off')}
                        </Button>
                    )}
                </Alert>
            )}
            <dl className='zmbtl-facts'>
                <div>
                    <dt>{t('overview.server')}</dt>
                    <dd>
                        <Dot tone={state === 'running' ? 'good' : state === 'offline' ? 'off' : 'warn'} />
                        {t(`state.${state}`)}
                    </dd>
                    <Quiet>
                        <Name>{data.name}</Name>
                    </Quiet>
                </div>
                <div>
                    <dt>{t('overview.players')}</dt>
                    <dd>{!running ? '0' : online.data ? `${online.data.players.length}${data.maxPlayers ? ` / ${data.maxPlayers}` : ''}` : t('overview.unknown')}</dd>
                    <Quiet>
                        {!running ? t('overview.off') : online.error ? problem(online.error) : online.data?.players.length ? <Name>{listed(online.data.players.slice(0, 12), locale)}</Name> : online.data ? t('overview.nobody') : console ? t('overview.asking') : t('overview.no_console')}
                    </Quiet>
                    {running && console && (
                        <Small disabled={online.isFetching} onClick={() => online.refetch()}>
                            {t('overview.ask_again')}
                        </Small>
                    )}
                </div>
                <div>
                    <dt>{t('overview.day')}</dt>
                    <dd>{data.clock ? t('overview.day_number', { day: data.clock.day }) : t('overview.unknown')}</dd>
                    <Quiet>{data.clock ? `${day(data.clock.date, locale)}, ${data.clock.time}. ${t('overview.saved', { when: ago(data.clock.saved, locale) })}` : t('overview.no_clock')}</Quiet>
                </div>
                <div>
                    <dt>{t('overview.mods')}</dt>
                    <dd>{found ? found.lists.mods.length : t('overview.unknown')}</dd>
                    <Quiet>{found ? t('overview.items', { count: found.lists.items.length }) : mods.isFetching ? t('overview.asking') : mods.error ? problem(mods.error) : ''}</Quiet>
                </div>
            </dl>
            <Card title={t('overview.todo')}>
                {todo === 0 ? (
                    <p>
                        <Dot tone={mods.isFetching && !found ? 'off' : 'good'} />
                        {mods.isFetching && !found ? t('overview.asking') : data.ini === null ? t('overview.no_files') : t('overview.fine')}
                    </p>
                ) : (
                    <ul className='zmbtl-list'>
                        {data.ini === false && (
                            <li>
                                <Dot tone='bad' />
                                <span>
                                    {t('overview.no_ini', { name: data.name })}
                                    {data.others.length > 0 && ` ${t('overview.others', { names: listed(data.others, locale) })}`}
                                </span>
                            </li>
                        )}
                        {outdated.map((item) => (
                            <li key={item.id}>
                                <Dot tone='warn' />
                                <span>{t('overview.update', { name: item.title || item.id })}</span>
                                {mayRestart && <Small onClick={() => go('restarts')}>{t('overview.plan_restart')}</Small>}
                            </li>
                        ))}
                        {warnings.slice(0, 8).map((warning, n) => (
                            <li key={n}>
                                <Dot tone='warn' />
                                <span>{warned(t, warning, found!.items)}</span>
                                <Small onClick={() => go('mods')}>{t('overview.open_mods')}</Small>
                            </li>
                        ))}
                        {warnings.length > 8 && (
                            <li>
                                <Small onClick={() => go('mods')}>{t('overview.more', { count: warnings.length - 8 })}</Small>
                            </li>
                        )}
                    </ul>
                )}
            </Card>
            {data.clock === null && data.ini === true && data.state === 'offline' && (
                <Alert type='info' title={t('overview.first')}>
                    <Button onClick={() => void api.power('start').then(() => overview.refetch(), (error) => toast.error(problem(error)))}>{t('overview.start')}</Button>
                </Alert>
            )}
        </div>
    );
}
