import { useState } from '@wordpress/element';
import { Button, Tooltip } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { PeriodHeatmap } from '@prc/components';

import GroupAnalyticsModal from './group-analytics-modal';
import { useGroupAnalytics, useQuizAnalytics } from './use-analytics';
import { formatCompactNumber } from './utils';

function SummaryStat({ label, value }) {
	const numericValue = value || 0;
	return (
		<div className="summary-stat">
			<span className="stat-label">{label}</span>
			<Tooltip text={numericValue.toLocaleString()}>
				<span className="stat-value" tabIndex={0}>
					{formatCompactNumber(numericValue)}
				</span>
			</Tooltip>
		</div>
	);
}

function SummaryStats({ first24Hours, firstWeek, total }) {
	return (
		<div className="analytics-summary">
			<SummaryStat
				label={__('First 24 Hours', 'prc-quiz-builder')}
				value={first24Hours}
			/>
			<SummaryStat
				label={__('First Week', 'prc-quiz-builder')}
				value={firstWeek}
			/>
			<SummaryStat
				label={__('Total', 'prc-quiz-builder')}
				value={total}
			/>
		</div>
	);
}

/**
 * Submission analytics for a quiz, without any surrounding panel or modal chrome.
 *
 * Rendered inside a `PanelBody` by the editor inspector panel and inside a
 * `Modal` by the Quizzes DataViews list.
 *
 * @param {Object} props
 * @param {number} props.postId   Quiz post ID.
 * @param {string} props.idPrefix Prefix for generated control IDs, so the panel
 *                                and the modal can render at the same time.
 */
export function QuizAnalyticsContent({ postId, idPrefix = 'quiz-analytics' }) {
	const { data: quizAnalytics } = useQuizAnalytics(postId);

	if (!quizAnalytics) {
		return <p>{__('Loading analytics data…', 'prc-quiz-builder')}</p>;
	}

	// The report keys each year by name: month counts, plus day counts in `_days`.
	const years = Object.keys(quizAnalytics)
		.filter((key) => /^\d{4}$/.test(key))
		.sort((a, b) => b - a);
	const daily = Object.fromEntries(
		years.map((year) => [year, quizAnalytics[year]?._days])
	);

	return (
		<>
			<SummaryStats
				first24Hours={quizAnalytics.first_24_hours}
				firstWeek={quizAnalytics.first_week}
				total={quizAnalytics.total}
			/>

			{years.length > 0 && (
				<PeriodHeatmap
					id={idPrefix}
					years={years}
					log={quizAnalytics}
					daily={daily}
					formatValue={formatCompactNumber}
					text={{
						yearTotal: (total) =>
							sprintf(
								/* translators: %s: yearly submission total */
								__('Monthly Total: %s', 'prc-quiz-builder'),
								total
							),
						dayTotal: (month, total) =>
							sprintf(
								/* translators: 1: month label 2: day total */
								__(
									'Daily total for %1$s: %2$s',
									'prc-quiz-builder'
								),
								month,
								total
							),
						openMonth: (month) =>
							sprintf(
								/* translators: %s: month abbreviation */
								__(
									'View daily submissions for %s',
									'prc-quiz-builder'
								),
								month
							),
						noDays: __(
							'No daily submission data for this month yet.',
							'prc-quiz-builder'
						),
					}}
				/>
			)}
		</>
	);
}

/**
 * Community group analytics for a quiz, without any surrounding panel chrome.
 *
 * `groupsEnabled` is a prop rather than derived from the block editor store, so
 * this renders outside the editor (the DataViews list passes the value the
 * quiz list meta already carries).
 *
 * @param {Object}  props
 * @param {number}  props.postId        Quiz post ID.
 * @param {boolean} props.groupsEnabled Whether the controller enables groups.
 */
export function QuizGroupAnalyticsContent({ postId, groupsEnabled }) {
	if (!groupsEnabled) {
		return (
			<p className="quiz-group-analytics-panel__help">
				{__(
					'Enable community groups on the Quiz Controller block to see group analytics.',
					'prc-quiz-builder'
				)}
			</p>
		);
	}

	return <GroupAnalyticsEnabled postId={postId} />;
}

function GroupSummaryStats({ totalGroups, totalSubmissions }) {
	return (
		<div className="analytics-summary">
			<SummaryStat
				label={__('Total Groups', 'prc-quiz-builder')}
				value={totalGroups}
			/>
			<SummaryStat
				label={__('Group Submissions', 'prc-quiz-builder')}
				value={totalSubmissions}
			/>
		</div>
	);
}

function GroupAnalyticsEnabled({ postId }) {
	const { data: groupAnalytics, error } = useGroupAnalytics(postId);
	const [isModalOpen, setIsModalOpen] = useState(false);

	if (!groupAnalytics && !error) {
		return <p>{__('Loading group analytics…', 'prc-quiz-builder')}</p>;
	}

	const totalGroups = groupAnalytics?.total_groups ?? 0;
	const totalSubmissions = groupAnalytics?.total_submissions ?? 0;

	return (
		<>
			{error && (
				<p className="quiz-group-analytics-panel__error">{error}</p>
			)}
			<GroupSummaryStats
				totalGroups={totalGroups}
				totalSubmissions={totalSubmissions}
			/>
			{totalGroups > 0 ? (
				<Button
					variant="secondary"
					__next40pxDefaultSize
					style={{ width: '100%', justifyContent: 'center' }}
					onClick={() => setIsModalOpen(true)}
					className="quiz-group-analytics-panel__open-button"
				>
					{sprintf(
						/* translators: %d: number of community groups */
						__('View all groups (%d)', 'prc-quiz-builder'),
						totalGroups
					)}
				</Button>
			) : (
				<p className="quiz-group-analytics-panel__help">
					{__(
						'No community groups have been created for this quiz yet.',
						'prc-quiz-builder'
					)}
				</p>
			)}
			{isModalOpen && (
				<GroupAnalyticsModal
					onClose={() => setIsModalOpen(false)}
					groupAnalytics={groupAnalytics}
					isLoading={!groupAnalytics}
					error={error}
				/>
			)}
		</>
	);
}
