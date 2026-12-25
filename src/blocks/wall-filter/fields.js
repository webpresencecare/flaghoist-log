/**
 * The filter fields (Blocks::FILTER_FIELDS) and their default labels.
 */
import { __ } from '@wordpress/i18n';

export const FILTER_FIELDS = [
	'network',
	'project',
	'kind',
	'language',
	'year',
	'search',
];

export function filterLabels() {
	return {
		network: __( 'Network', 'flaghoist-log' ),
		project: __( 'Project', 'flaghoist-log' ),
		kind: __( 'Kind', 'flaghoist-log' ),
		language: __( 'Language', 'flaghoist-log' ),
		year: __( 'Year', 'flaghoist-log' ),
		search: __( 'Search', 'flaghoist-log' ),
	};
}
