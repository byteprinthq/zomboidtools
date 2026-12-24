import type { Field } from './api';

export type Value = Field['value'];

/**
 * What a preset sets. A choice of a numbered setting is found by the name the game itself gives it in the file, so nothing is
 * guessed: a setting or a choice that this version of the game does not have is left alone.
 */
type Want = { key: string; group?: string } & ({ choice: RegExp } | { to: number | boolean });

export const PRESETS: Record<string, Want[]> = {
    gentle: [
        { key: 'Zombies', choice: /^Low$/i },
        { key: 'PopulationMultiplier', group: 'ZombieConfig', to: 0.35 },
        { key: 'Speed', group: 'ZombieLore', choice: /^Shamblers$/i },
        { key: 'Strength', group: 'ZombieLore', choice: /^Weak$/i },
        { key: 'Toughness', group: 'ZombieLore', choice: /^Fragile$/i },
        { key: 'Helicopter', choice: /^Never$/i },
    ],
    hard: [
        { key: 'Zombies', choice: /^Very High$/i },
        { key: 'PopulationMultiplier', group: 'ZombieConfig', to: 1.6 },
        { key: 'Speed', group: 'ZombieLore', choice: /^Fast Shamblers$/i },
        { key: 'Toughness', group: 'ZombieLore', choice: /^Tough$/i },
        { key: 'Helicopter', choice: /^Sometimes$/i },
    ],
    builders: [
        { key: 'ConstructionPreventsLootRespawn', to: true },
        { key: 'HoursForLootRespawn', to: 168 },
        { key: 'Helicopter', choice: /^Never$/i },
    ],
    loot: [
        ...['FoodLoot', 'CannedFoodLoot', 'LiteratureLoot', 'SurvivalGearsLoot', 'MedicalLoot', 'WeaponLoot', 'RangedWeaponLoot', 'AmmoLoot', 'MechanicsLoot', 'OtherLoot'].map((key) => ({ key, choice: /^Common$/i })),
        ...['FoodLootNew', 'CannedFoodLootNew', 'LiteratureLootNew', 'SurvivalGearsLootNew', 'MedicalLootNew', 'WeaponLootNew', 'RangedWeaponLootNew', 'AmmoLootNew', 'MechanicsLootNew', 'OtherLootNew', 'ToolLootNew', 'ClothingLootNew', 'ContainerLootNew', 'MaterialLootNew', 'FarmingLootNew', 'SkillBookLoot'].map((key) => ({ key, to: 1.6 })),
    ],
};

export function changes(name: string, fields: Field[]): Record<string, Value> {
    const out: Record<string, Value> = {};
    for (const want of PRESETS[name]!) {
        const field = fields.find((one) => one.key === want.key && one.group === (want.group ?? ''));
        if (!field) continue;
        const value = 'choice' in want ? field.options.find((option) => want.choice.test(option.label))?.value : want.to;
        if (value === undefined || (typeof value === 'boolean') !== (field.type === 'bool') || value === field.value) continue;
        if (typeof value === 'number' && ((field.min !== null && value < field.min) || (field.max !== null && value > field.max))) continue;
        out[field.path] = value;
    }
    return out;
}
