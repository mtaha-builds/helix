/**
 * Label / value list that accepts React nodes as values (KeyValue only renders scalars).
 */
export default function Facts( { items = [] } ) {
	return (
		<dl className="hlx-f-vulnerabilities__facts">
			{ items.map( ( it ) => (
				<div key={ it.key } className="hlx-f-vulnerabilities__fact">
					<dt>{ it.label }</dt>
					<dd>{ it.value }</dd>
				</div>
			) ) }
		</dl>
	);
}
