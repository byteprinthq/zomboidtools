import { Button, cn, Dialog, Spinner } from '@pterodactyl/sdk';
import type { ReactNode } from 'react';
import { useWords } from './words';
import { mark } from './mark';

/** Loading and "did not work", the same everywhere. */
export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t, problem } = useWords();
    return error ? (
        <div role='alert' className='zmbtl-problem'>
            <p>{problem(error)}</p>
            <Button isSecondary color='grey' className='zmbtl-text' onClick={again}>
                {t('again')}
            </Button>
        </div>
    ) : (
        <div className='zmbtl-waiting'>
            <Spinner />
        </div>
    );
}

/** A small dot in front of a word. The word says it, the colour only helps. */
export const Dot = ({ tone }: { tone: 'good' | 'bad' | 'warn' | 'off' }) => <span aria-hidden className={cn('zmbtl-dot', `zmbtl-dot-${tone}`)} />;

export const Quiet = ({ children, className }: { children: ReactNode; className?: string }) => <p className={cn('zmbtl-quiet', className)}>{children}</p>;

/** A name or folder from outside keeps its own direction. */
export const Name = ({ children }: { children: ReactNode }) => <bdi dir='auto'>{children}</bdi>;

export const Small = ({ children, className, ...rest }: { children: ReactNode } & React.ButtonHTMLAttributes<HTMLButtonElement>) => (
    <button type='button' className={cn('zmbtl-small', className)} {...rest}>
        {children}
    </button>
);

/** A question before something that changes or stops things. It shows what will happen. */
export function Ask({ open, title, go, danger, pending, error, disabled, onClose, onGo, children }: {
    open: boolean;
    title: string;
    go: string;
    danger?: boolean;
    pending?: boolean;
    error?: unknown;
    disabled?: boolean;
    onClose: () => void;
    onGo: () => void;
    children: ReactNode;
}) {
    const { t, problem, dir } = useWords();
    return (
        <Dialog hideCloseIcon open={open} title={title} preventExternalClose={pending} onClose={onClose}>
            <div ref={mark} className='zmbtl-ask' dir={dir}>
                {children}
                {!!error && (
                    <p role='alert' className='zmbtl-wrong'>
                        {problem(error)}
                    </p>
                )}
            </div>
            <Dialog.Footer>
                <Button isSecondary color='grey' className='zmbtl-text' disabled={pending} onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button color={danger ? 'red' : 'primary'} isLoading={pending} disabled={disabled} onClick={onGo}>
                    {go}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** What a change adds and takes away. */
export function Diff({ title, before, after }: { title: string; before: string[]; after: string[] }) {
    const { t } = useWords();
    const added = after.filter((one) => !before.includes(one));
    const gone = before.filter((one) => !after.includes(one));
    const moved = !added.length && !gone.length && before.join(';') !== after.join(';');
    if (before.join(';') === after.join(';')) return null;
    return (
        <section className='zmbtl-diff'>
            <h4>{title}</h4>
            {added.length > 0 && (
                <p>
                    <Dot tone='good' />
                    {t('added')}: <Name>{added.join('; ')}</Name>
                </p>
            )}
            {gone.length > 0 && (
                <p>
                    <Dot tone='bad' />
                    {t('removed')}: <Name>{gone.join('; ')}</Name>
                </p>
            )}
            {moved && (
                <p>
                    <Dot tone='warn' />
                    {t('reordered')}
                </p>
            )}
        </section>
    );
}
