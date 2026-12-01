/**
 * The badge feature of the editor: whether readers see the badge under the post, and a button
 * to hide it there (decisions T8 and W24). It talks to the badge's route only.
 */
import type { EditorFeature } from '../editor/feature';
import { BadgeSection } from './section';

/**
 * Creates the feature for this page.
 */
export function createBadgeFeature(): EditorFeature {
	return { name: 'badge', Section: BadgeSection };
}
