/**
 * Field module: JS parts of the Quizzes list fields that `Quiz_List` declares in PHP.
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { chartBar } from '@wordpress/icons';

const PAGE_EXTRA_EVENT = 'prcWpAdminDataview.pageExtra';

function openStats(item) {
	window.dispatchEvent(
		new CustomEvent(PAGE_EXTRA_EVENT, {
			detail: { type: 'quiz-stats', payload: item },
		})
	);
}

function count(key) {
	return {
		getValue: ({ item }) => item?.[key] ?? 0,
		render: ({ item }) => (
			<span>{(item?.[key] ?? 0).toLocaleString()}</span>
		),
	};
}

export default {
	quizType: {
		getValue: ({ item }) => item?.quiz_type || '',
	},
	submissions: count('submissions'),
	stats: {
		getValue: ({ item }) =>
			item?.submissions || item?.groups_enabled
				? __('Available', 'prc-quiz-builder')
				: __('Unavailable', 'prc-quiz-builder'),
		render: ({ item }) => {
			const hasStats = !!item?.submissions || !!item?.groups_enabled;
			return (
				<Button
					icon={chartBar}
					label={__('View analytics', 'prc-quiz-builder')}
					size="compact"
					disabled={!hasStats}
					onClick={(event) => {
						event.stopPropagation();
						if (hasStats) {
							openStats(item);
						}
					}}
				/>
			);
		},
	},
	groupsEnabled: {
		getValue: ({ item }) => (item?.groups_enabled ? '1' : '0'),
	},
	displayType: {
		getValue: ({ item }) => item?.display_type || '',
	},
	questionCount: {
		getValue: ({ item }) => item?.question_count ?? 0,
	},
	first24Hours: count('first_24_hours'),
	firstWeek: count('first_week'),
};
