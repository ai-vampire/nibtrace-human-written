/**
 * The editor script: the Writing record sidebar, the short Writing record panel of the Post
 * tab that opens it (decision W15), and the features that fill them. The sidebar stays open
 * while the author types, which the Post tab does not: selecting a block switches it away. A
 * feature is a folder under src/ that exports a factory returning an EditorFeature; adding or
 * removing one is one line in the list below (decision T8).
 *
 * build/editor.js is this file compiled with `@wordpress/scripts`: `npm run build` at the
 * repository's root.
 */
import { Button, PanelBody } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	PluginSidebar,
	PluginSidebarMoreMenuItem,
} from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import { createBadgeFeature } from '../badge/feature';
import { createEvidenceFeature } from '../evidence/feature';
import { createRecordingFeature } from '../record/feature';
import { LiveText } from '../record/live';
import { createSharingFeature } from '../sharing/feature';
import type { EditorFeature } from './feature';

const PLUGIN = 'nibtrace';

/** Name of the sidebar; the editor knows it as `${ PLUGIN }/${ SIDEBAR }`. */
const SIDEBAR = 'writing-record';

/** Settings the server prints into the page (includes/Recording/EditorAssets.php). */
const serverSettings = ( window as unknown as { nibtrace?: unknown } ).nibtrace;

/** The text the recorder holds: the recording feature publishes it, the evidence feature reads it. */
const live = new LiveText();

const recording = createRecordingFeature( serverSettings, live );

const features: readonly EditorFeature[] = [
	recording,
	createEvidenceFeature( live, recording ),
	createSharingFeature(),
	createBadgeFeature(),
];

/** A pen over a line: the sidebar's icon in the top bar and the Options menu. */
const icon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
		focusable="false"
	>
		<path d="M4 19h16v1.5H4zM14.5 4.5l3 3L9 16H6v-3z" />
	</svg>
);

/**
 * The sidebar, its entry in the Options menu, and the short panel of the Post tab.
 */
function WritingRecord() {
	const { enableComplementaryArea } = useDispatch(
		'core/interface'
	) as unknown as {
		enableComplementaryArea: ( scope: string, identifier: string ) => void;
	};
	const title = __( 'Writing record', 'nibtrace-human-written' );

	return (
		<>
			<PluginSidebarMoreMenuItem target={ SIDEBAR } icon={ icon }>
				{ title }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar name={ SIDEBAR } title={ title } icon={ icon }>
				<PanelBody>
					{ features.map( ( { name, Section } ) => (
						<Section key={ name } />
					) ) }
				</PanelBody>
			</PluginSidebar>
			<PluginDocumentSettingPanel
				name={ PLUGIN }
				title={ title }
				className="nibtrace-writing-record-panel"
			>
				{ features.map( ( { name, Summary } ) =>
					Summary ? <Summary key={ name } /> : null
				) }
				<Button
					variant="secondary"
					onClick={ () =>
						enableComplementaryArea(
							'core',
							`${ PLUGIN }/${ SIDEBAR }`
						)
					}
				>
					{ __(
						'Open the writing record',
						'nibtrace-human-written'
					) }
				</Button>
			</PluginDocumentSettingPanel>
		</>
	);
}

registerPlugin( PLUGIN, { render: WritingRecord } );
