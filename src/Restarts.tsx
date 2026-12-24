import { Alert, Button, Card, Input, Select, Switch, toast, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useState } from 'react';
import { useChange, useRead, type Overview, type Restart } from './api';
import { Ask, Pending, Quiet } from './ui';
import { ago, exactly, useWords } from './words';

export function Restarts() {
    const { t, locale, problem } = useWords();
    const may = useServerPermission('control.restart');
    const query = useRead<Overview>('overview', 'overview', { every: 15_000 });
    const [say, setSay] = useState('');
    const [message, setMessage] = useState<string | null>(null);
    const [minutes, setMinutes] = useState(5);
    const [delay, setDelay] = useState<number | null>(null);
    const [asks, setAsks] = useState(false);
    const data = query.data;
    const restart = data?.restart;
    useEffect(() => {
        if (restart && message === null) setMessage(restart.message);
    }, [restart, message]);
    const put = (next: Restart) => ({ ...data!, restart: next });
    const announce = useChange('said', (api, text: string) => api.send<{ answer: string[] }>('post', 'announce', { text }), () => {
        setSay('');
        toast.success(t('restarts.sent'));
    }, false);
    const plan = useChange('overview', async (api, _: void) => put(await api.send<Restart>('post', 'restart', { minutes, message })), () => setAsks(false));
    const cancel = useChange('overview', async (api, _: void) => put(await api.send<Restart>('delete', 'restart')), () => toast.success(t('restarts.called_off')));
    const watch = useChange('overview', async (api, on: boolean) => put(await api.send<Restart>('put', 'watch', { watch: on, delay: delay ?? restart!.delay, message })), () => toast.success(t('restarts.saved')));

    if (!data || !restart) return <Pending error={query.error} again={() => query.refetch()} />;
    const running = data.state === 'running';
    const options = [1, 5, 10, 15, 30].map((n) => ({ value: String(n), label: t('restarts.minutes', { count: n }) }));

    return (
        <div className='zmbtl-stack'>
            {!running && <Alert type='info'>{t('restarts.off')}</Alert>}
            {restart.note && <Alert type='warning'>{t(`restarts.note_${restart.note}`)}</Alert>}
            {restart.at !== null && (
                <Alert type='warning' title={t(restart.reason === 'mods' ? 'restarts.coming_mods' : 'restarts.coming', { time: exactly(new Date(restart.at * 1000).toISOString(), locale) })}>
                    <Button isSecondary color='grey' className='zmbtl-text' disabled={!may} isLoading={cancel.isPending} onClick={() => cancel.mutate()}>
                        {t('restarts.call_off')}
                    </Button>
                </Alert>
            )}
            <Card title={t('restarts.announce')}>
                <form
                    className='zmbtl-bar'
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (say.trim()) announce.mutate(say);
                    }}
                >
                    <Input dir='auto' aria-label={t('restarts.announce')} placeholder={t('restarts.announce_hint')} maxLength={200} value={say} onChange={(event) => setSay(event.target.value)} />
                    <Button type='submit' disabled={!running || !say.trim()} isLoading={announce.isPending}>{t('restarts.send')}</Button>
                </form>
                {!!announce.error && <p role='alert' className='zmbtl-wrong'>{problem(announce.error)}</p>}
            </Card>
            {may && (
                <Card title={t('restarts.title')}>
                    <div className='zmbtl-picks' role='group' aria-label={t('restarts.in')}>
                        {[1, 5, 10, 15, 30].map((n) => (
                            <button key={n} type='button' aria-pressed={minutes === n} onClick={() => setMinutes(n)}>
                                {t('restarts.minutes', { count: n })}
                            </button>
                        ))}
                    </div>
                    <label htmlFor='zmbtl-message'>{t('restarts.message')}</label>
                    <Input id='zmbtl-message' dir='auto' placeholder={t('restarts.message_default')} maxLength={200} value={message ?? ''} onChange={(event) => setMessage(event.target.value)} />
                    <Quiet>{t('restarts.message_about')}</Quiet>
                    <Button color='red' disabled={!running || restart.at !== null} onClick={() => { plan.reset(); setAsks(true); }}>
                        {t('restarts.plan')}
                    </Button>
                </Card>
            )}
            {may && (
                <Card title={t('restarts.watch_title')}>
                    <Switch checked={restart.watch} disabled={watch.isPending} onChange={(on) => watch.mutate(on)} label={t('restarts.watch')} description={t('restarts.watch_about')} controlPosition='end' />
                    <label htmlFor='zmbtl-delay'>{t('restarts.delay')}</label>
                    <Select
                        id='zmbtl-delay'
                        value={String(delay ?? restart.delay)}
                        onChange={(value) => setDelay(Number(value))}
                        options={options}
                    />
                    {delay !== null && delay !== restart.delay && restart.watch && <Button isLoading={watch.isPending} onClick={() => watch.mutate(true)}>{t('save')}</Button>}
                    {!!watch.error && <p role='alert' className='zmbtl-wrong'>{problem(watch.error)}</p>}
                    {restart.watch && <Quiet>{restart.checked ? t('restarts.checked', { when: ago(new Date(restart.checked * 1000).toISOString(), locale) }) : t('restarts.not_yet')}</Quiet>}
                </Card>
            )}
            <Ask open={asks} title={t('restarts.ask', { count: minutes })} go={t('restarts.plan')} danger pending={plan.isPending} error={plan.error} onClose={() => setAsks(false)} onGo={() => plan.mutate()}>
                <p>{t('restarts.ask_about')}</p>
            </Ask>
        </div>
    );
}
