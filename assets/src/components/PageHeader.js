/**
 * PageHeader (all pages) and Hero (dashboard): flat surfaces, hairline borders. ThemeToggle switches light/dark.
 */
import { __ } from '@wordpress/i18n';
import Icon from './Icon';
import { Link } from './Button';
import { useTheme } from '../app/theme';

export function ThemeToggle( { className = '' } ) {
	const { theme, toggle } = useTheme();
	const dark = theme === 'dark';
	return (
		<button
			type="button"
			className={ 'hlx-theme-toggle ' + className }
			onClick={ toggle }
			aria-pressed={ dark ? 'true' : 'false' }
			title={
				dark
					? __( 'Switch to light theme', 'helix' )
					: __( 'Switch to dark theme', 'helix' )
			}
		>
			<Icon name={ dark ? 'sun' : 'moon' } size={ 16 } />
			<span className="screen-reader-text">
				{ __( 'Dark theme', 'helix' ) }
			</span>
		</button>
	);
}

// Decorative background removed: headers stay flat and calm.
function Aurora() {
	return null;
}

export function Hero( {
	eyebrow,
	title,
	subtitle,
	meta,
	actions,
	aside,
	children,
	className = '',
} ) {
	return (
		<div className={ 'hlx-hero ' + className }>
			<Aurora />
			<div className="hlx-hero__inner">
				<div className="hlx-hero__main">
					{ eyebrow ? (
						<div className="hlx-hero__eyebrow">{ eyebrow }</div>
					) : null }
					<h1 className="hlx-hero__title">{ title }</h1>
					{ subtitle ? (
						<div className="hlx-hero__subtitle">{ subtitle }</div>
					) : null }
					{ meta && meta.length ? (
						<ul className="hlx-hero__meta">
							{ meta.filter( Boolean ).map( ( m, i ) => (
								<li
									key={ m.key || i }
									className="hlx-hero__chip"
								>
									{ m.icon ? (
										<Icon name={ m.icon } size={ 14 } />
									) : null }
									<span className="hlx-hero__chip-label">
										{ m.label }
									</span>
									<span className="hlx-hero__chip-value">
										{ m.value }
									</span>
								</li>
							) ) }
						</ul>
					) : null }
					{ actions ? (
						<div className="hlx-hero__actions">{ actions }</div>
					) : null }
					{ children }
				</div>
				{ aside ? (
					<div className="hlx-hero__aside">{ aside }</div>
				) : null }
			</div>
		</div>
	);
}

export function PageHeader( {
	title,
	description,
	icon,
	actions,
	eyebrow,
	back,
	badge,
	className = '',
} ) {
	return (
		<div className={ 'hlx-page-header ' + className }>
			<Aurora />
			<div className="hlx-page-header__inner">
				{ back ? (
					<Link
						to={ back.page }
						params={ back.params }
						className="hlx-page-header__back"
					>
						<Icon name="arrow-left" size={ 14 } />
						<span>
							{ back.label || __( 'Back', 'helix' ) }
						</span>
					</Link>
				) : null }
				<div className="hlx-page-header__row">
					{ icon ? (
						<span className="hlx-page-header__icon">
							<Icon name={ icon } size={ 24 } />
						</span>
					) : null }
					<div className="hlx-page-header__text">
						{ eyebrow ? (
							<div className="hlx-page-header__eyebrow">
								{ eyebrow }
							</div>
						) : null }
						<h1 className="hlx-page-header__title">
							{ title }
							{ badge ? (
								<span className="hlx-page-header__badge">
									{ badge }
								</span>
							) : null }
						</h1>
						{ description ? (
							<p className="hlx-page-header__desc">
								{ description }
							</p>
						) : null }
					</div>
					{ actions ? (
						<div className="hlx-page-header__actions">
							{ actions }
						</div>
					) : null }
				</div>
			</div>
		</div>
	);
}

export default PageHeader;
