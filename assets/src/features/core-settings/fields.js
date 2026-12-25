/**
 * Form pieces shared by the Settings and Monitoring pages.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Icon, TextField, Toggle } from '../../components';
import { SCHEMA } from './useSettingsForm';

export function SettingToggle( { form, name, label, help, disabled } ) {
	return (
		<div className="hlx-setting">
			<Toggle
				label={ label }
				help={ help }
				checked={ !! form.draft[ name ] }
				disabled={ disabled || form.saving }
				onChange={ ( v ) => form.set( name, v ) }
			/>
			{ form.errors[ name ] ? (
				<p className="hlx-field__help is-error">
					{ form.errors[ name ] }
				</p>
			) : null }
		</div>
	);
}

export function SettingNumber( { form, name, label, help, disabled } ) {
	const def = SCHEMA[ name ] || {};
	return (
		<div className="hlx-setting hlx-setting--number">
			<TextField
				label={ label }
				type="number"
				inputMode="numeric"
				min={ def.min }
				max={ def.max }
				step={ 1 }
				value={ form.draft[ name ] }
				onChange={ ( v ) => form.set( name, v ) }
				onBlur={ () => form.blur( name ) }
				disabled={ disabled || form.saving }
				help={
					help ||
					( def.max !== undefined
						? sprintf(
								/* translators: 1: minimum, 2: maximum */
								__( 'From %1$s to %2$s.', 'helix' ),
								def.min.toLocaleString(),
								def.max.toLocaleString()
							)
						: undefined )
				}
				error={ form.errors[ name ] }
			/>
		</div>
	);
}

export function SaveBar( { form, label } ) {
	const count = form.changed.length;
	return (
		<div
			className={
				'hlx-savebar' +
				( count ? ' is-dirty' : '' ) +
				( form.saveError ? ' has-error' : '' )
			}
		>
			<div
				className="hlx-savebar__status"
				role="status"
				aria-live="polite"
			>
				{ form.saveError ? (
					<>
						<Icon name="alert-octagon" size={ 16 } />
						<span>{ form.saveError }</span>
					</>
				) : count ? (
					<>
						<Icon name="circle-dot" size={ 16 } />
						<span>
							{ sprintf(
								/* translators: %s: number of changed settings */
								_n(
									'%s unsaved change',
									'%s unsaved changes',
									count,
									'helix'
								),
								count.toLocaleString()
							) }
						</span>
					</>
				) : form.savedAt ? (
					<>
						<Icon name="check-circle" size={ 16 } />
						<span>
							{ __( 'All changes saved.', 'helix' ) }
						</span>
					</>
				) : (
					<span className="hlx-muted">
						{ __( 'No unsaved changes.', 'helix' ) }
					</span>
				) }
			</div>
			<div className="hlx-savebar__actions">
				<Button
					variant="ghost"
					onClick={ form.reset }
					disabled={ ! count || form.saving }
				>
					{ __( 'Discard', 'helix' ) }
				</Button>
				<Button
					variant="primary"
					icon="check"
					type="submit"
					loading={ form.saving }
					disabled={ ! count }
				>
					{ label || __( 'Save settings', 'helix' ) }
				</Button>
			</div>
		</div>
	);
}
