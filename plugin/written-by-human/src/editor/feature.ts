/**
 * The contract of an editor feature (decision T8): a part of the Writing record sidebar, an
 * optional line in the short Writing record panel of the Post tab, plus whatever the feature
 * starts in the background when the editor script loads.
 */
import type { ComponentType } from 'react';

export interface EditorFeature {
	/** Unique key of the feature's parts. */
	readonly name: string;
	/** The feature's part of the Writing record sidebar. */
	readonly Section: ComponentType;
	/** The feature's line in the Post tab's short Writing record panel, if it has one. */
	readonly Summary?: ComponentType;
}
