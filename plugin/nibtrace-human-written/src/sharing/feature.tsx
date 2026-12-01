/**
 * The sharing feature of the editor: evidence links in the Writing record sidebar (decision
 * T8). It talks to the links' routes only.
 */
import type { EditorFeature } from '../editor/feature';
import { SharingSection } from './section';

/**
 * Creates the feature for this page.
 */
export function createSharingFeature(): EditorFeature {
	return { name: 'sharing', Section: SharingSection };
}
