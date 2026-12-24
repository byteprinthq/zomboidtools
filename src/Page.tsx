import { PageHeading, ServerContentBlock, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useState, type ComponentType } from 'react';
import { Mods } from './Mods';
import { Overview } from './Overview';
import { People } from './People';
import { Restarts } from './Restarts';
import { Sandbox } from './Sandbox';
import { World } from './World';
import { useWords } from './words';

export type Go = (part: string) => void;

const parts: Record<string, ComponentType<{ go: Go }>> = { overview: Overview, mods: Mods, sandbox: Sandbox, people: People, world: World, restarts: Restarts };

const asked = () => new URLSearchParams(location.hash.slice(1)).get('part') ?? '';

export default function Page() {
    const { t, silent, dir } = useWords();
    const files = useServerPermission('file.read');
    const reads = useServerPermission('file.read-content');
    const sandbox = useServerPermission('ext.zomboidtools.sandbox');
    const people = useServerPermission('ext.zomboidtools.people');
    const world = useServerPermission('ext.zomboidtools.world');
    const restart = useServerPermission('ext.zomboidtools.restart');
    const console = useServerPermission('control.console');
    const open = ['overview', files && reads && 'mods', sandbox && files && reads && 'sandbox', people && files && reads && 'people', world && files && reads && 'world', restart && console && 'restarts'].filter((one) => typeof one === 'string');
    const [chosen, setChosen] = useState(asked);
    const part = open.includes(chosen) ? chosen : 'overview';
    const Part = parts[part]!;
    // On a phone the tabs scroll sideways.
    useEffect(() => {
        document.getElementById(`zmbtl-tab-${part}`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [part, silent]);
    const go: Go = (to) => {
        setChosen(to);
        // So that a reload or a link leads to the same part.
        history.replaceState(history.state, '', `#part=${to}`);
    };

    if (silent) return null;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='zmbtl-page'>
                <PageHeading title={t('title')} description={t('about')} />
                <div role='tablist' aria-label={t('title')} className='zmbtl-tabs'>
                    {open.map((one, n) => (
                        <button
                            key={one}
                            type='button'
                            role='tab'
                            id={`zmbtl-tab-${one}`}
                            aria-selected={part === one}
                            aria-controls='zmbtl-part'
                            tabIndex={part === one ? 0 : -1}
                            className='zmbtl-tab'
                            onClick={() => go(one)}
                            onKeyDown={(event) => {
                                const right = getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1;
                                const step = event.key === 'ArrowRight' ? right : event.key === 'ArrowLeft' ? -right : 0;
                                if (!step) return;
                                const next = open[(n + step + open.length) % open.length]!;
                                go(next);
                                document.getElementById(`zmbtl-tab-${next}`)?.focus();
                            }}
                        >
                            {t(`tabs.${one}`)}
                        </button>
                    ))}
                </div>
                <div role='tabpanel' id='zmbtl-part' aria-labelledby={`zmbtl-tab-${part}`} key={part} className='zmbtl-part'>
                    <Part go={go} />
                </div>
            </div>
        </ServerContentBlock>
    );
}
