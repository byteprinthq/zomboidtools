import { Alert, Button, Card, Input, Select, Switch, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useApi, useChange, useRead, type People as Data } from './api';
import { Ask, Dot, Name, Pending, Quiet, Small } from './ui';
import { listed, useWords } from './words';

interface Act {
    do: 'kick' | 'ban' | 'unban' | 'banid' | 'unbanid' | 'level' | 'add' | 'remove';
    name?: string;
    steamid?: string;
    level?: string;
    reason?: string;
    ip?: boolean;
    password?: string;
}

export function People() {
    const { t, locale, problem } = useWords();
    const console = useServerPermission('control.console');
    const api = useApi();
    const query = useRead<Data>('people', 'people');
    const running = query.data?.state === 'running';
    const online = useRead<{ players: string[] }>('online', 'people/online', { enabled: running && console });
    const [asked, setAsked] = useState<Act | null>(null);
    const [answer, setAnswer] = useState<{ act: Act; lines: string[] } | null>(null);
    const [search, setSearch] = useState('');
    const [fresh, setFresh] = useState({ name: '', password: '' });
    const [steamid, setSteamid] = useState('');
    const act = useChange('answer', (a, value: Act) => a.send<{ answer: string[] }>('post', 'people', value), (data, value) => {
        setAsked(null);
        setAnswer({ act: value, lines: data.answer });
        if (value.do === 'add') setFresh({ name: '', password: '' });
        // The game writes its database a moment later.
        setTimeout(() => {
            void api.client.invalidateQueries({ queryKey: api.key('people') });
            void api.client.invalidateQueries({ queryKey: api.key('online') });
        }, 1500);
    }, false);

    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const may = console && running;
    const ask = (value: Act) => {
        act.reset();
        setAsked(value);
    };
    const accounts = data.accounts.filter((one) => `${one.name} ${one.steamid}`.toLowerCase().includes(search.trim().toLowerCase()));
    const nameable = (name: string) => /^[^"\\\p{C}]{1,64}$/u.test(name);

    return (
        <div className='zmbtl-stack'>
            {!running && <Alert type='info'>{t('people.off')}</Alert>}
            {answer && (
                <Alert type='info' title={t('people.answered', { name: answer.act.name || answer.act.steamid || '' })}>
                    {answer.lines.length ? (
                        <pre className='zmbtl-answer' dir='ltr'>{answer.lines.join('\n')}</pre>
                    ) : (
                        t('people.silent')
                    )}
                    <Small onClick={() => setAnswer(null)}>{t('close')}</Small>
                </Alert>
            )}
            {running && console && (
                <Card title={t('people.online')}>
                    {online.error ? (
                        <p role='alert' className='zmbtl-wrong'>{problem(online.error)}</p>
                    ) : !online.data ? (
                        <Quiet>{t('overview.asking')}</Quiet>
                    ) : online.data.players.length === 0 ? (
                        <Quiet>{t('overview.nobody')}</Quiet>
                    ) : (
                        <ul className='zmbtl-list'>
                            {online.data.players.map((name) => (
                                <li key={name}>
                                    <Dot tone='good' />
                                    <span className='zmbtl-grow'>
                                        <Name>{name}</Name>
                                    </span>
                                    {nameable(name) && (
                                        <>
                                            <Small onClick={() => ask({ do: 'kick', name, reason: '' })}>{t('people.kick')}</Small>
                                            <Small onClick={() => ask({ do: 'ban', name, reason: '', ip: false })}>{t('people.ban')}</Small>
                                        </>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <Small disabled={online.isFetching} onClick={() => online.refetch()}>{t('overview.ask_again')}</Small>
                </Card>
            )}
            <Card title={t('people.accounts')}>
                {!data.found ? (
                    <Quiet>{t('people.no_database', { path: data.path })}</Quiet>
                ) : (
                    <>
                        {data.accounts.length > 6 && <Input type='search' aria-label={t('people.search')} placeholder={t('people.search')} value={search} onChange={(event) => setSearch(event.target.value)} />}
                        {accounts.length === 0 && <Quiet>{t('people.nobody')}</Quiet>}
                        <ul className='zmbtl-list'>
                            {accounts.slice(0, 200).map((one) => (
                                <li key={one.name}>
                                    <span className='zmbtl-grow'>
                                        <Name>{one.name}</Name>
                                        {one.banned && <span className='zmbtl-tag'><Dot tone='bad' />{t('people.banned')}</span>}
                                        {one.steamid && <Quiet><bdi>{one.steamid}</bdi></Quiet>}
                                    </span>
                                    {may && nameable(one.name) ? (
                                        <>
                                            <span className='zmbtl-level'>
                                                <Select
                                                    aria-label={t('people.level', { name: one.name })}
                                                    value={data.levels.includes(one.level) ? one.level : 'none'}
                                                    onChange={(level) => level !== one.level && ask({ do: 'level', name: one.name, level: String(level) })}
                                                    options={data.levels.map((level) => ({ value: level, label: t(`levels.${level}`) }))}
                                                />
                                            </span>
                                            <Small onClick={() => ask({ do: 'remove', name: one.name })}>{t('people.remove')}</Small>
                                            {!one.banned && <Small onClick={() => ask({ do: 'ban', name: one.name, reason: '', ip: false })}>{t('people.ban')}</Small>}
                                        </>
                                    ) : (
                                        <span className='zmbtl-quiet'>{data.levels.includes(one.level) ? t(`levels.${one.level}`) : one.level}</span>
                                    )}
                                </li>
                            ))}
                        </ul>
                        {accounts.length > 200 && <Quiet>{t('people.more', { count: accounts.length - 200 })}</Quiet>}
                    </>
                )}
            </Card>
            {may && (
                <Card title={t('people.add_title')}>
                    <Quiet>{t('people.add_about')}</Quiet>
                    <form
                        className='zmbtl-bar'
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (nameable(fresh.name) && /^[^"\\\s]{1,64}$/.test(fresh.password)) ask({ do: 'add', name: fresh.name, password: fresh.password });
                        }}
                    >
                        <Input aria-label={t('people.name')} placeholder={t('people.name')} autoComplete='off' maxLength={64} value={fresh.name} onChange={(event) => setFresh({ ...fresh, name: event.target.value })} />
                        <Input type='password' aria-label={t('people.password')} placeholder={t('people.password')} autoComplete='new-password' maxLength={64} value={fresh.password} onChange={(event) => setFresh({ ...fresh, password: event.target.value })} />
                        <Button type='submit' disabled={!nameable(fresh.name) || !/^[^"\\\s]{1,64}$/.test(fresh.password)}>{t('people.add')}</Button>
                    </form>
                </Card>
            )}
            <Card title={t('people.bans')}>
                {data.bans.length === 0 ? (
                    <Quiet>{t('people.no_bans')}</Quiet>
                ) : (
                    <ul className='zmbtl-list'>
                        {data.bans.map((ban, n) => (
                            <li key={n}>
                                <Dot tone='bad' />
                                <span className='zmbtl-grow'>
                                    <Name>{ban.name}</Name>
                                    <Quiet>{listed([t(`people.by_${ban.kind}`), ban.reason].filter(Boolean), locale)}</Quiet>
                                </span>
                                {may && nameable(ban.name) && <Small onClick={() => ask(ban.kind === 'steamid' ? { do: 'unbanid', steamid: ban.name } : { do: 'unban', name: ban.name })}>{t('people.unban')}</Small>}
                            </li>
                        ))}
                    </ul>
                )}
                {may && (
                    <form
                        className='zmbtl-bar'
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (/^7656\d{13}$/.test(steamid)) ask({ do: 'banid', steamid });
                        }}
                    >
                        <Input dir='ltr' inputMode='numeric' aria-label={t('people.steamid')} placeholder={t('people.steamid')} maxLength={17} value={steamid} onChange={(event) => setSteamid(event.target.value.trim())} />
                        <Button type='submit' isSecondary color='grey' className='zmbtl-text' disabled={!/^7656\d{13}$/.test(steamid)}>{t('people.ban_id')}</Button>
                    </form>
                )}
            </Card>
            <Ask
                open={asked !== null}
                title={asked ? t(`people.ask_${asked.do}`, { name: asked.name || asked.steamid || '', level: asked.level ? t(`levels.${asked.level}`) : '' }) : ''}
                go={asked ? t(`people.go_${asked.do}`) : ''}
                danger={!!asked && ['kick', 'ban', 'banid', 'remove'].includes(asked.do)}
                pending={act.isPending}
                error={act.error}
                onClose={() => setAsked(null)}
                onGo={() => act.mutate(asked!)}
            >
                {asked && (asked.do === 'kick' || asked.do === 'ban') && <Input aria-label={t('people.reason')} placeholder={t('people.reason')} maxLength={120} value={asked.reason ?? ''} onChange={(event) => setAsked({ ...asked, reason: event.target.value })} />}
                {asked?.do === 'ban' && <Switch checked={asked.ip ?? false} onChange={(ip) => setAsked({ ...asked, ip })} label={t('people.ip')} controlPosition='end' />}
                {asked && <Quiet>{t(`people.about_${asked.do}`)}</Quiet>}
            </Ask>
        </div>
    );
}
