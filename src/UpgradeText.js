import { useEffect } from '@wordpress/element';

import { sprintf } from '@wordpress/i18n';

import {
	getUpgrade,
	getUpgradeText,
	trackUpgrade,
} from '../vue/src/models/rop_upgrades';

// The places counted since the editor was opened.
const counted = new Set();

const UpgradeText = ({ place, feature }) => {
	const upgrade = getUpgrade(place);

	useEffect(() => {
		if (upgrade && !counted.has(place)) {
			counted.add(place);
			trackUpgrade('upgrade-message-opened', place);
		}
	}, [ place, upgrade ]);

	if (!upgrade) {
		return null;
	}

	return (
		<>
			{getUpgradeText(place, feature)}{' '}
			<a
				href={upgrade.link}
				target="_blank"
				rel="noreferrer"
				onClick={() => trackUpgrade('upgrade-link-clicked', place)}
			>
				{sprintf(ropApiSettings.labels.upgrades.link, upgrade.plan)}
			</a>
		</>
	);
};

export default UpgradeText;
