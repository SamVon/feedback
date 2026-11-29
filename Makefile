VERSION ?= latest
REGISTRY ?= easy-gold-feedback
SERVER_ADDRESS ?= 188.166.186.147
SSH_USER ?= deploy
SSH_OPTIONS ?= -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=6
REMOTE_DIR ?= app
PLATFORM ?= linux/amd64
COMPOSE_DIR ?= /home/deploy/easygold-backend/docker

.PHONY: deploy build save checksum upload remove-file run-deploy resume-deploy deploy-remote check-server
.DEFAULT_GOAL := deploy

# Commands
deploy:
	$(MAKE) check-server
	$(MAKE) build
	$(MAKE) save
	$(MAKE) upload
	$(MAKE) deploy-remote
	$(MAKE) remove-file

run-deploy: deploy

resume-deploy:
	$(MAKE) upload
	$(MAKE) deploy-remote
	$(MAKE) remove-file

build:
	npm run build
	docker build . -t ${REGISTRY}:${VERSION} -f Dockerfile --platform=$(PLATFORM)

save:
	bash -o pipefail -c 'docker save "$(REGISTRY):$(VERSION)" | gzip > app.tgz.tmp'
	mv app.tgz.tmp app.tgz

checksum:
	@test -s app.tgz || { echo 'Run make save before uploading.' >&2; exit 1; }
	shasum -a 256 app.tgz > app.tgz.sha256

check-server:
	@test -n "$(SERVER_ADDRESS)" || { echo 'Set SERVER_ADDRESS to the deployment server.' >&2; exit 1; }

upload: check-server checksum
	@command -v rsync >/dev/null || { echo 'rsync is required on the build machine.' >&2; exit 1; }
	ssh $(SSH_OPTIONS) $(SSH_USER)@$(SERVER_ADDRESS) "command -v rsync >/dev/null && mkdir -p '$(REMOTE_DIR)'"
	@attempt=1; until rsync -tc --partial --partial-dir=.feedback-upload-partial --progress --timeout=120 \
		-e 'ssh $(SSH_OPTIONS)' app.tgz app.tgz.sha256 deploy-test.sh $(SSH_USER)@$(SERVER_ADDRESS):$(REMOTE_DIR)/; do \
		if [ "$$attempt" -ge 3 ]; then echo 'Upload failed. Run make resume-deploy to continue with the same archive.' >&2; exit 1; fi; \
		echo 'Connection interrupted. Retrying the upload from saved partial data...'; \
		attempt=$$((attempt + 1)); sleep 5; \
	done

remove-file:
	rm -f app.tgz app.tgz.sha256

deploy-remote: check-server
	ssh $(SSH_OPTIONS) $(SSH_USER)@$(SERVER_ADDRESS) "cd '$(REMOTE_DIR)' && bash ./deploy-test.sh '$(REGISTRY):$(VERSION)' '$(COMPOSE_DIR)'"
