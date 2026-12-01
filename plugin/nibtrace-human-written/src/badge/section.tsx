/**
 * The reader badge in the Writing record sidebar (decision W24): whether readers see the badge
 * under this post, and a button that hides it here or shows it again. The part shows only when
 * the site shows the badge on the post's content type.
 */
import { Button, Notice } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { onRecordingSwitched } from '../editor/recording-switch';
import { HEADING, messageOf } from '../evidence/ui';
import { fetchBadge, saveBadge } from './api';
import type { BadgeState } from './api';

interface EditorSelectors {
	getCurrentPostId: () => number | null;
	getCurrentPostAttribute: ( name: string ) => unknown;
}

/**
 * Renders the badge's part of the sidebar for the post being edited; another post starts
 * afresh.
 */
export function BadgeSection() {
	const postId = useSelect(
		( select ) =>
			( select( 'core/editor' ) as EditorSelectors ).getCurrentPostId(),
		[]
	);
	// The saved author, whose notice decides: a save that changes the author changes the answer.
	const author = useSelect(
		( select ) =>
			(
				select( 'core/editor' ) as EditorSelectors
			 ).getCurrentPostAttribute( 'author' ),
		[]
	);

	return postId ? (
		<BadgeOfPost key={ postId } postId={ postId } author={ author } />
	) : null;
}

/**
 * The badge's part of the sidebar for one post.
 *
 * @param props        Props.
 * @param props.postId The post.
 * @param props.author Its saved author.
 */
function BadgeOfPost( {
	postId,
	author,
}: {
	readonly postId: number;
	readonly author: unknown;
} ) {
	const [ state, setState ] = useState< BadgeState | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ status, setStatus ] = useState( '' );
	const [ loads, setLoads ] = useState( 0 );
	// Only the answer to the latest request is shown, so a reading overtaken by a change is not.
	const latest = useRef( 0 );

	useEffect( () => {
		let current = true;
		const request = ++latest.current;
		fetchBadge( postId ).then(
			( answer ) => {
				if ( current && request === latest.current ) {
					setState( answer );
					setError( null );
				}
			},
			( failure: unknown ) => {
				// Without the badge feature on the server there is no route, and nothing to show.
				if (
					current &&
					request === latest.current &&
					! isMissingRoute( failure )
				) {
					setError( messageOf( failure ) );
				}
			}
		);
		return () => {
			current = false;
		};
	}, [ postId, author, loads ] );

	// Turning recording on accepts the current notice, which decides whether readers see it.
	useEffect(
		() =>
			onRecordingSwitched( 'nibtrace/badge', () =>
				setLoads( ( count ) => count + 1 )
			),
		[]
	);

	if ( state === null && error === null ) {
		return null;
	}
	if ( state !== null && ! state.enabled ) {
		return null;
	}

	async function change( hidden: boolean ): Promise< void > {
		const request = ++latest.current;
		setBusy( true );
		setError( null );
		setStatus( '' );
		try {
			const saved = await saveBadge( postId, hidden );
			if ( request === latest.current ) {
				setState( saved );
			} else {
				// A reading that started meanwhile may have seen the post before the change.
				setLoads( ( count ) => count + 1 );
			}
			setStatus(
				hidden
					? __(
							'The badge is hidden on this post.',
							'nibtrace-human-written'
						)
					: __(
							'The badge shows on this post again.',
							'nibtrace-human-written'
						)
			);
		} catch ( failure ) {
			setError( messageOf( failure ) );
		} finally {
			setBusy( false );
		}
	}

	return (
		<>
			<h3 style={ HEADING }>
				{ __( 'Reader badge', 'nibtrace-human-written' ) }
			</h3>
			{ state !== null && <p>{ describe( state ) }</p> }
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ state === null && error !== null && (
				<Button
					variant="link"
					onClick={ () => setLoads( ( count ) => count + 1 ) }
				>
					{ __( 'Load the badge again', 'nibtrace-human-written' ) }
				</Button>
			) }
			{ state !== null && (
				<Button
					variant="secondary"
					onClick={ () => void change( ! state.hidden ) }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ state.hidden
						? __(
								'Show the badge on this post',
								'nibtrace-human-written'
							)
						: __(
								'Hide the badge on this post',
								'nibtrace-human-written'
							) }
				</Button>
			) }
			<p role="status">{ status }</p>
		</>
	);
}

/**
 * Whether readers see the badge on the post, in words.
 *
 * @param state The badge's state on the post.
 */
function describe( state: BadgeState ): string {
	if ( state.hidden ) {
		return __(
			'Readers do not see the badge on this post: it is hidden here.',
			'nibtrace-human-written'
		);
	}
	if ( ! state.authorInformed ) {
		return __(
			'Readers do not see the badge on this post yet: its author has not accepted the current recording notice, which says that readers can see a summary.',
			'nibtrace-human-written'
		);
	}
	if ( state.othersInformed === false ) {
		return __(
			'Readers do not see the badge on this post yet: someone else who wrote in it has not accepted the current recording notice, which says that readers can see a summary. They see it the next time they open the Writing record.',
			'nibtrace-human-written'
		);
	}
	return __(
		'Readers see a summary of this post’s writing record in a badge: the facts the site chose to show.',
		'nibtrace-human-written'
	);
}

/**
 * Whether a failed request found no route, as when the server has no badge feature.
 *
 * @param failure What was thrown.
 */
function isMissingRoute( failure: unknown ): boolean {
	return (
		typeof failure === 'object' &&
		failure !== null &&
		( failure as { code?: unknown } ).code === 'rest_no_route'
	);
}
