/**
 * The evidence feature of the editor: the facts, the tier, the state of the record, the author
 * note and the deletion of one's own record in the Writing record sidebar. It reads the text
 * the recording feature publishes and the evidence route; deleting goes through the recording
 * feature, which owns the record (decision T8).
 */
import type { EditorFeature } from '../editor/feature';
import type { LiveText } from '../record/live';
import { EvidenceSection } from './section';

/** What the evidence feature asks of the recording feature. */
export interface RecordActions {
	/** Deletes the user's own sessions of a post; resolves with how many were deleted. */
	readonly deleteRecord: ( post: number ) => Promise< number >;
}

/**
 * Creates the feature for this page.
 *
 * @param live   The text the recorder holds, published by the recording feature.
 * @param record What the recording feature does for this feature.
 */
export function createEvidenceFeature(
	live: LiveText,
	record: RecordActions
): EditorFeature {
	function Section() {
		return (
			<EvidenceSection
				live={ live }
				deleteRecord={ record.deleteRecord }
			/>
		);
	}
	return { name: 'evidence', Section };
}
