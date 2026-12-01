/**
 * Evidence links in the Writing record sidebar (PLAN.md sections 2 and 4, decisions E2, E7 and
 * W20): create a secret link to the evidence of the post, with an expiry and, if asked for, the
 * replay; see the post's links and revoke them. A new link's address is shown once, because the
 * server keeps only its hash.
 */
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { onRecordDeleted, RecordDeletionNote } from '../editor/record-deletion';
import { formatTime } from '../evidence/display';
import { HEADING, messageOf } from '../evidence/ui';
import { createLink, EXPIRY_DAYS, fetchLinks, revokeLink } from './api';
import type { CreatedLink, EvidenceLink, ExpiryDays } from './api';

interface EditorSelectors {
	getCurrentPostId: () => number | null;
}

const ACTIONS = {
	display: 'flex',
	justifyContent: 'flex-end',
	gap: '8px',
	marginTop: '16px',
};

/**
 * Renders the evidence links of the post being edited.
 */
export function SharingSection() {
	const postId = useSelect(
		( select ) =>
			( select( 'core/editor' ) as EditorSelectors ).getCurrentPostId(),
		[]
	);
	const [ links, setLinks ] = useState< EvidenceLink[] | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ status, setStatus ] = useState( '' );
	const [ open, setOpen ] = useState( false );
	const [ loads, setLoads ] = useState( 0 );

	useEffect( () => {
		if ( ! postId ) {
			return;
		}
		let current = true;
		fetchLinks( postId ).then(
			( answer ) => {
				if ( current ) {
					setLinks( answer );
					setError( null );
				}
			},
			( failure: unknown ) => {
				if ( current ) {
					setError( messageOf( failure ) );
				}
			}
		);
		return () => {
			current = false;
		};
	}, [ postId, loads ] );

	// The user's links on the post go with their record of it.
	useEffect(
		() =>
			onRecordDeleted( 'nibtrace/sharing', ( post ) => {
				if ( post === postId ) {
					setLoads( ( count ) => count + 1 );
				}
			} ),
		[ postId ]
	);

	const working =
		links?.filter( ( link ) => link.own && link.state === 'active' )
			.length ?? 0;

	async function revoke( link: EvidenceLink ): Promise< void > {
		setStatus( '' );
		try {
			const revoked = await revokeLink( link.id );
			setLinks(
				( list ) =>
					list?.map( ( item ) =>
						item.id === revoked.id ? revoked : item
					) ?? null
			);
			setError( null );
			setStatus(
				__( 'The link was revoked.', 'nibtrace-human-written' )
			);
		} catch ( failure ) {
			setError( messageOf( failure ) );
		}
	}

	if ( ! postId ) {
		return null;
	}

	return (
		<>
			<h3 style={ HEADING }>
				{ __( 'Evidence links', 'nibtrace-human-written' ) }
			</h3>
			<p>
				{ __(
					'A secret link shows the evidence of this post to someone outside the site, without a login. It covers your own writing sessions.',
					'nibtrace-human-written'
				) }
			</p>
			<Button
				variant="secondary"
				onClick={ () => {
					setStatus( '' );
					setOpen( true );
				} }
			>
				{ __( 'Create an evidence link', 'nibtrace-human-written' ) }
			</Button>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ links === null && error !== null && (
				<Button
					variant="link"
					onClick={ () => setLoads( ( count ) => count + 1 ) }
				>
					{ __( 'Load the links again', 'nibtrace-human-written' ) }
				</Button>
			) }
			{ links !== null && links.length > 0 && (
				<LinkList links={ links } onRevoke={ revoke } />
			) }
			<p role="status">{ status }</p>
			{ working > 0 && (
				<RecordDeletionNote>
					<p>
						{ sprintf(
							/* translators: %d: number of evidence links. */
							_n(
								'%d evidence link you created for this post is deleted too, so whoever holds it can no longer open it.',
								'%d evidence links you created for this post are deleted too, so whoever holds them can no longer open them.',
								working,
								'nibtrace-human-written'
							),
							working
						) }
					</p>
				</RecordDeletionNote>
			) }
			{ open && (
				<ShareDialog
					post={ postId }
					onClose={ ( created ) => {
						setOpen( false );
						if ( created ) {
							setLoads( ( count ) => count + 1 );
						}
					} }
				/>
			) }
		</>
	);
}

/**
 * The post's links with their state.
 *
 * @param props          Props.
 * @param props.links    Links.
 * @param props.onRevoke Revokes a link.
 */
function LinkList( {
	links,
	onRevoke,
}: {
	readonly links: readonly EvidenceLink[];
	readonly onRevoke: ( link: EvidenceLink ) => void;
} ) {
	return (
		<ul>
			{ links.map( ( link ) => {
				const created = formatTime( link.createdAt );
				return (
					<li key={ link.id }>
						<strong>
							{ link.own
								? __( 'Your link', 'nibtrace-human-written' )
								: sprintf(
										/* translators: %s: name of the person who created the link. */
										__(
											'Link of %s',
											'nibtrace-human-written'
										),
										link.creator.name
									) }
						</strong>
						{ ', ' }
						{ sprintf(
							/* translators: %s: date and time. */
							__( 'created on %s', 'nibtrace-human-written' ),
							created
						) }
						<br />
						{ stateText( link ) }
						<br />
						{ link.replay
							? __( 'With the replay.', 'nibtrace-human-written' )
							: __(
									'Without the replay.',
									'nibtrace-human-written'
								) }{ ' ' }
						{ link.lastOpenedAt === null
							? __( 'Not opened yet.', 'nibtrace-human-written' )
							: sprintf(
									/* translators: %s: date and time. */
									__(
										'Last opened on %s.',
										'nibtrace-human-written'
									),
									formatTime( link.lastOpenedAt )
								) }
						{ link.state === 'active' && (
							<>
								<br />
								<Button
									variant="link"
									isDestructive
									onClick={ () => onRevoke( link ) }
								>
									{ sprintf(
										/* translators: %s: date and time the link was created. */
										__(
											'Revoke the link created on %s',
											'nibtrace-human-written'
										),
										created
									) }
								</Button>
							</>
						) }
					</li>
				);
			} ) }
		</ul>
	);
}

/**
 * Whether a link works, in words.
 *
 * @param link Link.
 */
function stateText( link: EvidenceLink ): string {
	if ( link.state === 'revoked' && link.revokedAt !== null ) {
		return sprintf(
			/* translators: %s: date and time. */
			__( 'Revoked on %s.', 'nibtrace-human-written' ),
			formatTime( link.revokedAt )
		);
	}
	if ( link.expiresAt === null ) {
		return __( 'Works until it is revoked.', 'nibtrace-human-written' );
	}
	if ( link.state === 'expired' ) {
		return sprintf(
			/* translators: %s: date and time. */
			__( 'Expired on %s.', 'nibtrace-human-written' ),
			formatTime( link.expiresAt )
		);
	}
	return sprintf(
		/* translators: %s: date and time. */
		__( 'Works until %s.', 'nibtrace-human-written' ),
		formatTime( link.expiresAt )
	);
}

/**
 * The dialog that creates a link, then shows its address once.
 *
 * @param props         Props.
 * @param props.post    Post ID.
 * @param props.onClose Closes the dialog; true when a link was created.
 */
function ShareDialog( {
	post,
	onClose,
}: {
	readonly post: number;
	readonly onClose: ( created: boolean ) => void;
} ) {
	const [ expires, setExpires ] = useState< ExpiryDays >( null );
	const [ replay, setReplay ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ created, setCreated ] = useState< CreatedLink | null >( null );
	const [ copied, setCopied ] = useState( '' );

	async function create(): Promise< void > {
		setBusy( true );
		setError( null );
		try {
			setCreated( await createLink( post, expires, replay ) );
		} catch ( failure ) {
			setError( messageOf( failure ) );
		} finally {
			setBusy( false );
		}
	}

	function copy( url: string ): void {
		const clipboard = window.navigator.clipboard as Clipboard | undefined;
		if ( ! clipboard ) {
			setCopied(
				__(
					'Select the link and copy it with your keyboard.',
					'nibtrace-human-written'
				)
			);
			return;
		}
		clipboard.writeText( url ).then(
			() =>
				setCopied(
					__( 'The link was copied.', 'nibtrace-human-written' )
				),
			() =>
				setCopied(
					__(
						'The link could not be copied; select it and copy it with your keyboard.',
						'nibtrace-human-written'
					)
				)
		);
	}

	return (
		<Modal
			title={
				created === null
					? __( 'Create an evidence link', 'nibtrace-human-written' )
					: __( 'Your evidence link', 'nibtrace-human-written' )
			}
			onRequestClose={ () => {
				if ( ! busy ) {
					onClose( created !== null );
				}
			} }
		>
			{ created === null ? (
				<>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'The link works',
							'nibtrace-human-written'
						) }
						value={ expires === null ? 'none' : String( expires ) }
						options={ EXPIRY_DAYS.map( ( days ) => ( {
							value: days === null ? 'none' : String( days ),
							label:
								days === null
									? __(
											'Until you revoke it',
											'nibtrace-human-written'
										)
									: sprintf(
											/* translators: %d: number of days. */
											__(
												'For %d days',
												'nibtrace-human-written'
											),
											days
										),
						} ) ) }
						onChange={ ( value ) =>
							setExpires(
								EXPIRY_DAYS.find(
									( days ) =>
										( days === null
											? 'none'
											: String( days ) ) === value
								) ?? null
							)
						}
					/>
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'Replay of the writing',
							'nibtrace-human-written'
						) }
						value={ replay ? 'included' : 'left-out' }
						options={ [
							{
								value: 'left-out',
								label: __(
									'Not included',
									'nibtrace-human-written'
								),
							},
							{
								value: 'included',
								label: __(
									'Included',
									'nibtrace-human-written'
								),
							},
						] }
						onChange={ ( value ) =>
							setReplay( value === 'included' )
						}
					/>
					{ replay && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The replay shows the text you deleted later and, while the post is not public, text the public cannot see. On a post that others wrote in too, it also shows the text that was in the post when your sessions started.',
								'nibtrace-human-written'
							) }
						</Notice>
					) }
					<p>
						{ __(
							'Anyone holding the link can check whether a paragraph they already have is in the post. While the post is not public (a draft, pending review, scheduled, private or protected by a password), the link shows what the public cannot see, so treat it as sensitive.',
							'nibtrace-human-written'
						) }
					</p>
					{ error !== null && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<div style={ ACTIONS }>
						<Button
							variant="tertiary"
							onClick={ () => onClose( false ) }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __( 'Cancel', 'nibtrace-human-written' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => void create() }
							isBusy={ busy }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __(
								'Create the link',
								'nibtrace-human-written'
							) }
						</Button>
					</div>
				</>
			) : (
				<>
					<p>
						{ __(
							'Copy the link now: it is shown only this once. You can revoke it at any time.',
							'nibtrace-human-written'
						) }
					</p>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'Evidence link',
							'nibtrace-human-written'
						) }
						value={ created.url }
						readOnly
						onChange={ () => undefined }
						onFocus={ ( event ) => event.currentTarget.select() }
					/>
					<div style={ ACTIONS }>
						<Button
							variant="secondary"
							onClick={ () => copy( created.url ) }
						>
							{ __( 'Copy the link', 'nibtrace-human-written' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => onClose( true ) }
						>
							{ __( 'Done', 'nibtrace-human-written' ) }
						</Button>
					</div>
					<p role="status">{ copied }</p>
				</>
			) }
		</Modal>
	);
}
