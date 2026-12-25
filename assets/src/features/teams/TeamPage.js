/**
 * /team — Helix roles for WordPress users, the permission matrix and its audit trail.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Badge,
	Switch,
	Select,
	Callout,
	DataTable,
	Tabs,
	Modal,
	Avatar,
	SearchInput,
	EmptyState,
	ErrorState,
	SkeletonCard,
	RelativeTime,
	Checkbox,
	CodeBlock,
	Stack,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { teams } from './api';

const ASSIGNABLE = [ 'administrator', 'developer', 'analyst', 'client' ];
const ROLE_TONE = { owner: 'brand', administrator: 'info', developer: 'success', analyst: 'neutral', client: 'warning' };

function AddMember( { open, onClose, roles, onAdded } ) {
	const shell = useShell();
	const [ search, setSearch ] = useState( '' );
	const [ pick, setPick ] = useState( null );
	const [ role, setRole ] = useState( 'analyst' );
	const [ busy, setBusy ] = useState( false );
	const { data, loading } = useApi( () => ( open ? teams.users( search ) : Promise.resolve( null ) ), [ open, search ] );
	const items = ( data && data.items ) || [];
	const save = () => {
		setBusy( true );
		teams
			.assign( pick.user_id, role )
			.then( ( res ) => {
				shell.toast.success( sprintf( /* translators: %s: user */ __( '%s added to the team', 'helix' ), pick.name ) );
				onAdded( res );
				onClose();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ __( 'Add a team member', 'helix' ) }
			description={ __( 'Pick an existing WordPress user. Their WordPress role does not change; the Helix role only controls what they can do inside Helix.', 'helix' ) }
			footer={
				<>
					<Button variant="secondary" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button>
					<Button variant="primary" onClick={ save } disabled={ ! pick } loading={ busy }>{ __( 'Add to team', 'helix' ) }</Button>
				</>
			}
		>
			<Stack gap={ 3 }>
				<SearchInput label={ __( 'Find a user', 'helix' ) } value={ search } onChange={ setSearch } placeholder={ __( 'Name or email', 'helix' ) } />
				<ul className="hlx-f-teams__pick" role="listbox" aria-label={ __( 'Users', 'helix' ) } aria-busy={ loading }>
					{ items.map( ( u ) => (
						<li key={ u.user_id }>
							<button
								type="button"
								role="option"
								aria-selected={ !! pick && pick.user_id === u.user_id }
								className={ 'hlx-f-teams__pick-item' + ( pick && pick.user_id === u.user_id ? ' is-selected' : '' ) }
								onClick={ () => setPick( u ) }
							>
								<Avatar name={ u.name } size={ 28 } />
								<span>
									<strong>{ u.name }</strong>
									<span className="hlx-f-teams__muted">{ u.email }</span>
								</span>
							</button>
						</li>
					) ) }
					{ ! loading && ! items.length ? <li className="hlx-f-teams__muted">{ __( 'No users match.', 'helix' ) }</li> : null }
				</ul>
				<Select
					label={ __( 'Helix role', 'helix' ) }
					value={ role }
					onChange={ setRole }
					options={ ASSIGNABLE.map( ( r ) => ( { value: r, label: roles[ r ] || r } ) ) }
				/>
			</Stack>
		</Modal>
	);
}

function Members( { settings, onToggle } ) {
	const shell = useShell();
	const { data, loading, error, refetch } = useApi( () => teams.members(), [] );
	const [ adding, setAdding ] = useState( false );
	const [ items, setItems ] = useState( null );
	useEffect( () => setItems( data ), [ data ] );
	const d = items || data;
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	if ( ! d ) {
		return <SkeletonCard lines={ 5 } />;
	}
	const roles = d.roles || {};
	const change = ( row, role ) =>
		teams
			.assign( row.user_id, role )
			.then( ( res ) => {
				setItems( res );
				shell.toast.success( __( 'Role updated', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const remove = async ( row ) => {
		if ( ! ( await shell.confirm( { title: __( 'Remove from team?', 'helix' ), message: sprintf( /* translators: %s: name */ __( '%s loses their Helix role. WordPress administrators fall back to the default role for unassigned admins.', 'helix' ), row.name ), confirmLabel: __( 'Remove', 'helix' ), danger: true } ) ) ) {
			return;
		}
		teams.unassign( row.user_id ).then( setItems ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	const transfer = async ( row ) => {
		if ( ! ( await shell.confirm( { title: __( 'Transfer ownership?', 'helix' ), message: sprintf( /* translators: %s: name */ __( '%s becomes the Owner and always has every permission. You become an Administrator.', 'helix' ), row.name ), confirmLabel: __( 'Transfer', 'helix' ), danger: true } ) ) ) {
			return;
		}
		teams.transfer( row.user_id ).then( setItems ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	const columns = [
		{
			key: 'name',
			label: __( 'Person', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-teams__person">
					<Avatar name={ r.name } src={ r.avatar } size={ 32 } />
					<span>
						<strong>{ r.name }</strong>
						{ r.is_me ? <span className="hlx-f-teams__muted"> { __( '(you)', 'helix' ) }</span> : null }
						<span className="hlx-f-teams__muted hlx-f-teams__block">{ r.email }</span>
					</span>
				</span>
			),
		},
		{
			key: 'role',
			label: __( 'Helix role', 'helix' ),
			render: ( r ) =>
				r.is_owner || r.is_me || ! d.active ? (
					<Badge tone={ ROLE_TONE[ r.role ] || 'neutral' }>{ r.role_label }</Badge>
				) : (
					<Select hideLabel label={ sprintf( /* translators: %s: name */ __( 'Helix role for %s', 'helix' ), r.name ) } value={ r.role } onChange={ ( v ) => change( r, v ) } options={ ASSIGNABLE.map( ( x ) => ( { value: x, label: roles[ x ] } ) ) } />
				),
		},
		{ key: 'wp', label: __( 'WordPress role', 'helix' ), render: ( r ) => <span className="hlx-f-teams__muted">{ ( r.wp_roles || [] ).join( ', ' ) || '—' }</span> },
		{
			key: 'actions',
			label: __( 'Actions', 'helix' ),
			hideLabel: true,
			align: 'end',
			render: ( r ) =>
				d.active && ! r.is_owner && ! r.is_me ? (
					<Stack direction="row" gap={ 2 } justify="end">
						{ r.wp_admin && d.owner_id && ( window.helixData || {} ).userId === d.owner_id ? (
							<Button size="sm" variant="ghost" onClick={ () => transfer( r ) }>{ __( 'Make Owner', 'helix' ) }</Button>
						) : null }
						{ r.assigned ? <Button size="sm" variant="ghost" onClick={ () => remove( r ) }>{ __( 'Remove', 'helix' ) }</Button> : null }
					</Stack>
				) : null,
		},
	];
	return (
		<Stack gap={ 4 }>
			<Card>
				<Switch
					label={ __( 'Use team roles', 'helix' ) }
					checked={ !! settings.roles_enabled }
					onChange={ onToggle }
					help={ __( 'Off: every WordPress administrator can do everything in Helix (today\'s behaviour). On: each person gets a Helix role and the permissions below apply. You become the Owner, who always keeps full access.', 'helix' ) }
				/>
			</Card>
			{ d.active && ! d.core_aware ? (
				<Callout tone="info" title={ __( 'Who can open Helix', 'helix' ) }>
					{ __( 'Roles already limit what administrators can do in Helix. People who are not WordPress administrators can be listed now, and get into the Helix screens once this Helix version finishes rolling team access out to every page.', 'helix' ) }
				</Callout>
			) : null }
			<Card pad={ false }>
				<CardHeader
					title={ __( 'Team members', 'helix' ) }
					subtitle={ d.active ? __( 'Changes apply immediately and are written to the audit log.', 'helix' ) : __( 'Switch team roles on to assign roles.', 'helix' ) }
					actions={ d.active ? <Button icon="plus" variant="secondary" onClick={ () => setAdding( true ) }>{ __( 'Add member', 'helix' ) }</Button> : null }
				/>
				<DataTable caption={ __( 'Team members and their Helix roles', 'helix' ) } columns={ columns } rows={ d.items || [] } rowKey={ ( r ) => r.user_id } loading={ loading && ! d } empty={ <EmptyState compact title={ __( 'No team members yet', 'helix' ) } description={ __( 'Add the people who help look after this site.', 'helix' ) } /> } />
			</Card>
			<Card>
				<CardHeader title={ __( 'What each role can do', 'helix' ) } level={ 3 } />
				<dl className="hlx-f-teams__roles">
					{ Object.keys( d.descriptions || {} ).map( ( r ) => (
						<div key={ r }>
							<dt><Badge tone={ ROLE_TONE[ r ] }>{ roles[ r ] }</Badge></dt>
							<dd>{ d.descriptions[ r ] }</dd>
						</div>
					) ) }
				</dl>
			</Card>
			<Callout tone="neutral" title={ __( 'If you ever get locked out', 'helix' ) }>
				<p>{ __( 'The Owner can not be restricted, and nobody can change their own role. If the Owner is unavailable, add this line to wp-config.php to switch team roles off until you fix them:', 'helix' ) }</p>
				<CodeBlock code={ "define( 'HELIX_DISABLE_TEAMS', true );" } language="php" label={ __( 'Recovery line for wp-config.php', 'helix' ) } />
			</Callout>
			<AddMember open={ adding } onClose={ () => setAdding( false ) } roles={ roles } onAdded={ setItems } />
		</Stack>
	);
}

function Matrix( { active } ) {
	const shell = useShell();
	const { data, error, refetch } = useApi( () => teams.matrix(), [] );
	const [ draft, setDraft ] = useState( null );
	const [ role, setRole ] = useState( 'developer' );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		if ( data ) {
			setDraft( JSON.parse( JSON.stringify( data.matrix ) ) );
		}
	}, [ data ] );
	const dirty = useMemo( () => data && draft && JSON.stringify( draft ) !== JSON.stringify( data.matrix ), [ data, draft ] );
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	if ( ! data || ! draft ) {
		return <SkeletonCard lines={ 8 } />;
	}
	const actions = Object.keys( data.actions );
	const rows = draft[ role ] || {};
	const cell = ( area, act ) => {
		const row = rows[ area ] || rows[ '*' ] || {};
		return !! row[ act ];
	};
	const set = ( area, act, val ) => {
		const next = { ...draft, [ role ]: { ...rows } };
		const base = { ...( rows[ area ] || rows[ '*' ] || {} ) };
		base[ act ] = val;
		if ( act === 'view' && ! val ) {
			actions.forEach( ( a ) => ( base[ a ] = false ) );
		}
		if ( act !== 'view' && val ) {
			base.view = true;
		}
		next[ role ][ area ] = base;
		setDraft( next );
	};
	const save = () => {
		setBusy( true );
		teams
			.saveMatrix( draft )
			.then( () => {
				shell.toast.success( __( 'Permissions saved', 'helix' ) );
				refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const reset = async () => {
		if ( await shell.confirm( { title: __( 'Reset permissions?', 'helix' ), message: __( 'Every role goes back to the default permissions.', 'helix' ), confirmLabel: __( 'Reset', 'helix' ), danger: true } ) ) {
			teams.resetMatrix().then( refetch ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};
	const areas = [ [ '*', __( 'Everything else (default)', 'helix' ) ], ...Object.entries( data.areas ) ];
	return (
		<Stack gap={ 4 }>
			{ ! active ? <Callout tone="info">{ __( 'Team roles are off, so this matrix is not applied yet. You can prepare it now.', 'helix' ) }</Callout> : null }
			<Card pad={ false }>
				<CardHeader
					title={ __( 'Permission matrix', 'helix' ) }
					subtitle={ __( 'Pick a role, then tick what it may do in each area. "Apply fixes" covers anything that changes the site, such as cleanups and hardening.', 'helix' ) }
					actions={
						<Stack direction="row" gap={ 2 }>
							<Select hideLabel label={ __( 'Role', 'helix' ) } value={ role } onChange={ setRole } options={ Object.keys( draft ).map( ( r ) => ( { value: r, label: data.roles[ r ] } ) ) } />
							<Button variant="ghost" onClick={ reset }>{ __( 'Reset', 'helix' ) }</Button>
							<Button variant="primary" onClick={ save } disabled={ ! dirty } loading={ busy }>{ __( 'Save changes', 'helix' ) }</Button>
						</Stack>
					}
				/>
				<div className="hlx-f-teams__matrix-wrap">
					<table className="hlx-f-teams__matrix">
						<caption className="screen-reader-text">{ sprintf( /* translators: %s: role */ __( 'Permissions for %s', 'helix' ), data.roles[ role ] ) }</caption>
						<thead>
							<tr>
								<th scope="col">{ __( 'Area', 'helix' ) }</th>
								{ actions.map( ( a ) => <th key={ a } scope="col">{ data.actions[ a ] }</th> ) }
							</tr>
						</thead>
						<tbody>
							{ areas.map( ( [ area, label ] ) => (
								<tr key={ area } className={ area === '*' ? 'is-default' : '' }>
									<th scope="row">{ label }{ rows[ area ] || area === '*' ? null : <span className="hlx-f-teams__muted"> · { __( 'default', 'helix' ) }</span> }</th>
									{ actions.map( ( a ) => (
										<td key={ a }>
											<Checkbox hideLabel label={ sprintf( /* translators: 1: action, 2: area */ __( '%1$s: %2$s', 'helix' ), data.actions[ a ], label ) } checked={ cell( area, a ) } onChange={ ( v ) => set( area, a, v ) } />
										</td>
									) ) }
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			</Card>
			<p className="hlx-f-teams__muted">{ __( 'The Owner is not listed because the Owner always has every permission.', 'helix' ) }</p>
		</Stack>
	);
}

function Audit() {
	const [ page, setPage ] = useState( 1 );
	const { data, loading, error, refetch } = useApi( () => teams.audit( { page, per_page: 25 } ), [ page ] );
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	return (
		<Card pad={ false }>
			<CardHeader title={ __( 'Audit log', 'helix' ) } subtitle={ __( 'Every change to roles, permissions, ownership and portal links.', 'helix' ) } />
			<DataTable
				caption={ __( 'Permission audit log', 'helix' ) }
				columns={ [
					{ key: 'created_at', label: __( 'When', 'helix' ), render: ( r ) => <RelativeTime date={ r.created_at } /> },
					{ key: 'summary', label: __( 'Change', 'helix' ), primary: true },
					{ key: 'actor_name', label: __( 'By', 'helix' ), render: ( r ) => r.actor_name || '—' },
				] }
				rows={ ( data && data.items ) || [] }
				rowKey={ ( r ) => r.id }
				loading={ loading }
				page={ page }
				perPage={ 25 }
				total={ ( data && data.total ) || 0 }
				onPage={ setPage }
				empty={ <EmptyState compact title={ __( 'Nothing changed yet', 'helix' ) } description={ __( 'Role and permission changes appear here as they happen.', 'helix' ) } /> }
			/>
		</Card>
	);
}

export default function TeamPage() {
	const shell = useShell();
	const { data, error, refetch } = useApi( () => teams.settings(), [] );
	const [ tab, setTab ] = useState( 'members' );
	useEffect( () => {
		shell.setPageTitle( __( 'Team', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
	const toggle = async ( on ) => {
		if ( on && ! ( await shell.confirm( { title: __( 'Switch team roles on?', 'helix' ), message: __( 'You become the Owner. Other administrators get the default "Administrator" role until you change it, so nobody loses access by surprise.', 'helix' ), confirmLabel: __( 'Switch on', 'helix' ) } ) ) ) {
			return;
		}
		teams
			.saveSettings( { roles_enabled: on } )
			.then( () => {
				shell.toast.success( on ? __( 'Team roles are on', 'helix' ) : __( 'Team roles are off', 'helix' ) );
				refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	const settings = ( data && data.settings ) || {};
	return (
		<div className="hlx-f-teams">
			<PageHeader title={ __( 'Team', 'helix' ) } description={ __( 'Decide who can see, run, change and fix what in Helix.', 'helix' ) } icon="users" badge={ settings.roles_enabled ? <Badge tone="success">{ __( 'Roles on', 'helix' ) }</Badge> : <Badge tone="neutral">{ __( 'Roles off', 'helix' ) }</Badge> } />
			{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
			{ data && data.disabled_by_constant ? <Callout tone="warning" title={ __( 'Team roles are switched off in wp-config.php', 'helix' ) }>{ __( 'HELIX_DISABLE_TEAMS is set, so every administrator has full access. Remove the line when you have fixed the roles.', 'helix' ) }</Callout> : null }
			{ ! data && ! error ? <SkeletonCard lines={ 4 } /> : null }
			{ data ? (
				<Tabs
					label={ __( 'Team sections', 'helix' ) }
					selected={ tab }
					onSelect={ setTab }
					tabs={ [
						{ id: 'members', label: __( 'Members', 'helix' ), icon: 'users', content: <Members settings={ settings } onToggle={ toggle } /> },
						{ id: 'matrix', label: __( 'Permissions', 'helix' ), icon: 'lock', content: <Matrix active={ !! settings.roles_enabled } /> },
						{ id: 'audit', label: __( 'Audit log', 'helix' ), icon: 'history', content: <Audit /> },
					] }
				/>
			) : null }
		</div>
	);
}
