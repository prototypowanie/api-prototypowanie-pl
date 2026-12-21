.PHONY: validate test publish check

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	for f in app/lib/*.php app/public/*.php app/admin/*.php; do php -l "$$f"; done

test: validate
	php tests/test_router.php
	php tests/test_admin_and_checkout.php
	php tests/test_probes_shipping_marketplaces.php
	php tests/test_offers_and_live_pricing.php
	python3 -m unittest discover -s tests -p 'test_*.py'

publish:
	bash deploy/publish-plesk.sh

check: test
	wellman check
