import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// Vitest is only for pure TypeScript modules (COMMON-STANDARD §2).
export default defineConfig({
    resolve: { alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) } },
    test: { include: ['tests/js/**/*.test.ts'], environment: 'node' },
});
