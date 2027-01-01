/**
 * Entries closer than this to the first one of a group share at the same time, in seconds.
 */
const SAME_TIME = 60

/**
 * Put the sorted queue into groups that share at the same time.
 *
 * @template {{time: number}} T
 * @param {T[]} queue The queue entries, sorted by time.
 * @returns {T[][]}
 */
export const groupByTime = ( queue ) => {
	const groups = []
	for ( const entry of queue ) {
		const group = groups[ groups.length - 1 ]
		if ( group && entry.time - group[ 0 ].time < SAME_TIME ) {
			group.push( entry )
		} else {
			groups.push( [ entry ] )
		}
	}
	return groups
}

/**
 * Say how many accounts and posts share at the time of a group.
 *
 * @param {{post_id: number, post_data: {account_id: string}}[]} group  The entries of the group.
 * @param {Record<string, string>}                               labels The queue labels.
 * @returns {string}
 */
export const describeGroup = ( group, labels ) => {
	const { sprintf } = window.wp.i18n
	const accounts = new Set( group.map( ( entry ) => entry.post_data.account_id ) ).size
	const posts = new Set( group.map( ( entry ) => entry.post_id ) ).size

	if ( accounts === 1 ) {
		return group.length === 1 ? labels.one_account : sprintf( labels.one_account_posts, group.length )
	}
	if ( group.length > accounts ) {
		return sprintf( labels.accounts_shares, accounts, group.length )
	}
	return sprintf( posts === 1 ? labels.accounts_same_post : labels.accounts, accounts )
}
