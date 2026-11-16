/**
 * Vitest setup for the TypeScript unit tests (decision T7).
 */
import { defineConfig } from 'vitest/config';

export default defineConfig( {
	test: {
		include: [ 'tests/js/**/*.test.ts' ],
		environment: 'node',
	},
} );
