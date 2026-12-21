.PHONY: validate test publish publish-admin check

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	for f in app/lib/*.php app/public/*.php app/admin/*.php; do php -l "$$f"; done
	node --check app/public/client/payment-form.js

test: validate
	php tests/test_router.php
	python3 -m unittest discover -s tests -p 'test_*.py'

publish:
	bash deploy/publish-plesk.sh

publish-admin:
	bash deploy/publish-admin-plesk.sh

check: test
	wellman check
