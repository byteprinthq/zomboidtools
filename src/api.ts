import { http, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

export interface Restart {
    watch: boolean;
    delay: number;
    message: string;
    at: number | null;
    reason: 'hand' | 'mods' | null;
    note: 'rights' | 'skipped' | null;
    checked: number | null;
}

export interface Overview {
    move: Moving | null;
    state: string;
    name: string;
    ini: boolean | null;
    others: string[];
    clock: { day: number; date: string; time: string; saved: string } | null;
    maxPlayers: number | null;
    restart: Restart;
}

export interface Lists {
    items: string[];
    mods: string[];
    maps: string[];
}

export interface Mod {
    id: string;
    name: string;
    require: string[];
    maps: string[];
}

export interface Item {
    id: string;
    title: string;
    mods: Mod[] | null;
    said: string[];
    outdated: boolean;
    updated: number | null;
}

export interface Warning {
    kind: string;
    name: string;
    other?: string;
}

export interface ModsData {
    ini: boolean;
    path: string;
    sum: string;
    lists: Lists;
    items: Item[];
    local: Mod[];
    warnings: Warning[];
    repair: Lists;
    folder: boolean;
    partial: boolean;
    steam: boolean | null;
    updates: boolean;
    limit: number;
    history: { at: number }[];
}

export interface Looked {
    collection: boolean;
    steam: boolean | null;
    items: { id: string; title: string; mods: string[]; maps: string[]; unknown: boolean }[];
}

export interface Field {
    path: string;
    key: string;
    group: string;
    type: 'bool' | 'int' | 'float' | 'string';
    value: boolean | number | string;
    help: string;
    options: { value: number; label: string }[];
    min: number | null;
    max: number | null;
    default: string | null;
}

export interface Sandbox {
    found: boolean;
    readable: boolean;
    path: string;
    sum: string;
    fields: Field[];
    history: { at: number }[];
}

export interface People {
    found: boolean;
    path: string;
    state: string;
    levels: string[];
    accounts: { name: string; level: string; steamid: string; last: string; banned: string }[];
    bans: { kind: 'name' | 'steamid' | 'ip'; name: string; reason: string }[];
}

export interface Moving {
    kind: 'reset' | 'back';
    copy: string;
    done: number;
    total: number;
    why: 'running' | 'node' | 'stuck' | 'in_way' | 'folder' | null;
    stalled: boolean;
}
export interface WorldData {
    move: Moving | null;
    state: string;
    folder: string;
    parts: { id: string; names: string[]; count: number }[];
    copies: { id: string; at: number; parts: string[]; damaged: boolean }[];
}

/** The word a refusal of ours carries. */
export const stopOf = (error: unknown) => (error as { response?: { data?: { stop?: string } } } | null)?.response?.data?.stop;
export const aboutOf = (error: unknown) => (error as { response?: { data?: { about?: Record<string, string | number> } } } | null)?.response?.data?.about ?? {};

export function useApi() {
    const server = useCurrentServerRequired();
    const uuid = server.attributes.uuid;
    const base = `/api/client/servers/${uuid}/extensions/zomboidtools`;
    const client = useQueryClient();
    const key = (name: string) => ['zomboidtools', uuid, name];
    return {
        short: server.attributes.identifier,
        uuid,
        key,
        client,
        get: async <T>(path: string) => (await http.get<T>(`${base}/${path}`)).data,
        send: async <T>(method: 'post' | 'put' | 'delete', path: string, data?: unknown) => (await http.request<T>({ method, url: `${base}/${path}`, data })).data,
        power: (signal: 'start' | 'stop') => http.post(`/api/client/servers/${uuid}/power`, { signal }),
    };
}

/** A part of the page: asked once, again after a minute or on request. */
export function useRead<T>(name: string, path: string, options: { every?: number; enabled?: boolean } = {}) {
    const api = useApi();
    return useQuery({ queryKey: api.key(name), queryFn: () => api.get<T>(path), staleTime: 30_000, retry: false, refetchInterval: options.every ?? false, enabled: options.enabled ?? true });
}

/** A change whose answer is the new state of the part. */
export function useChange<T, V>(name: string, run: (api: ReturnType<typeof useApi>, value: V) => Promise<T>, done?: (data: T, value: V) => void, keep = true) {
    const api = useApi();
    return useMutation({
        mutationFn: (value: V) => run(api, value),
        onSuccess: (data, value) => {
            if (keep) api.client.setQueryData(api.key(name), data);
            done?.(data, value);
        },
    });
}
