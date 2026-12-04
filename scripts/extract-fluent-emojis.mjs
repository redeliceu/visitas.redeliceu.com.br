// Extrai só os emojis usados nas telas de desafios do pacote Fluent Emoji
// (Microsoft, MIT) para um módulo pequeno, sem embutir o pacote inteiro no build.
// Uso: npm run emojis:extract
import { readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const set = JSON.parse(
    readFileSync(
        require.resolve('@iconify-json/fluent-emoji-flat/icons.json'),
        'utf8',
    ),
);

const names = {
    rocket: 'rocket',
    fire: 'fire',
    clap: 'clapping-hands',
    star: 'glowing-star',
    trophy: 'trophy',
    medal1: '1st-place-medal',
    medal2: '2nd-place-medal',
    medal3: '3rd-place-medal',
    medal: 'sports-medal',
    party: 'party-popper',
    bolt: 'high-voltage',
    starPlain: 'star',
};

const lines = Object.entries(names).map(([key, name]) => {
    const icon = set.icons[name];
    if (!icon) {
        throw new Error(`Emoji não encontrado: ${name}`);
    }
    const data = {
        body: icon.body,
        width: icon.width ?? set.width ?? 32,
        height: icon.height ?? set.height ?? 32,
    };

    return `    ${key}: ${JSON.stringify(data)},`;
});

const output = `// Gerado por scripts/extract-fluent-emojis.mjs — não editar à mão.
// Fluent Emoji (Microsoft), licença MIT: https://github.com/microsoft/fluentui-emoji
import type { IconifyIcon } from '@iconify/react';

export const emojis = {
${lines.join('\n')}
} satisfies Record<string, IconifyIcon>;

export type EmojiName = keyof typeof emojis;
`;

writeFileSync(
    new URL('../resources/js/components/desafios/emojis.ts', import.meta.url),
    output,
);
console.log(`emojis.ts gerado com ${lines.length} emojis.`);
