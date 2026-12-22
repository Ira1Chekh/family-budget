# MongoDB as a single-node replica set: multi-document transactions (the category name guard)
# do not work on a standalone server. The same image is used by docker compose, bin/integration-tests.sh and CI.
FROM mongo:7.0.14

# No MONGO_INITDB_ROOT_* variables, so authentication stays off
CMD ["mongod", "--replSet", "rs0", "--bind_ip_all"]

# The health check also initiates the replica set on first start and reports healthy only once this node
# is the writable primary. The member is advertised as localhost:27017 (only mongod itself uses it):
# clients connect with directConnection=true, so the advertised name does not have to match their hostname.
HEALTHCHECK --interval=2s --timeout=5s --start-period=5s --retries=30 \
    CMD mongosh --quiet --eval "try { rs.status() } catch (e) { rs.initiate({ _id: 'rs0', members: [{ _id: 0, host: 'localhost:27017' }] }) } quit(db.hello().isWritablePrimary ? 0 : 1)"
