# Move a private Stoneward rehearsal

New Builder workspaces keep a random merchant identifier and a fixed seller key in the site database. The assignment ties an administrator to the merchant using their account ID and creation record. A second administrator has a separate workspace until the server operator explicitly transfers one. The operator tool runs only under PHP CLI. None of these commands enable production checkout, change pairing or transfer listener ownership.

## Before upgrading or moving

Keep one writable copy. Stop Builder, claim and issuer writes while taking a consistent backup and changing assignments. Preserve the complete Stoneward database including the `app_meta` table, catalog and originals, the private `VP3_BUILDER_STORAGE` tree including hidden files, and the complete `VP3_DISPATCH_STORAGE` register, offers and stock. Use a consistent SQLite backup or a clean shutdown, including pending journals. Keep the test issuer, site name and claim origin stable. Existing printed codes depend on that origin. Retain the matching private worker separately.

Use the new tool in the matching installation with the same account and environment settings as PHP. The CLI needs the site database configuration. Specify an absolute private `VP3_BUILDER_STORAGE` location outside the document root. If the previous site used the generated sibling folder, set this variable to the original folder before moving the web root. For a distributor use `VP3_DISPATCH_MODE=private-test` and the original register, site and origin. Verify the private registry against an independent inventory before approving any change.

## Adopt each existing path-based workspace once

Run this before opening Builder under a different root. Replace 1 with the original account ID and use the exact old absolute `SF_ROOT`, without a trailing slash. The tool derives the historical storage and merchant aliases. It never reads a web root selected by the client.

```sh
php tools/vp3-builder-merchant.php plan adopt 1 /original/stoneward
php tools/vp3-builder-merchant.php apply REVIEW adopt 1 /original/stoneward
php tools/vp3-builder-merchant.php status 1
```

Compare the drafts, editions, merchant, seller, orders and units. Replace `REVIEW` with the returned review digest only after checking the result. A stale plan or a different administrator record requires a new review. A fresh workspace needs no adoption. If a legacy edition contains distribution material but has never been connected to its private register, reconcile its original offer on the old installation before adoption. Do not improvise a replacement register or recreate orders.

## Move and compare

Move the approved copy to the new root, update the host-specific database location and point the private storage variables at the restored directories. Run `status` again before allowing writes. A moved site keeps the same assignment. Compare a frozen edition, a claimed gift, its original support record, representative USB or QR stock and a recipient-authorized redelivery. An empty replacement vault, another issuer or changed site name needs investigation. Stop if any counts, hashes or identifiers differ.

## Change administrator separately

```sh
php tools/vp3-builder-merchant.php plan transfer 1 2
php tools/vp3-builder-merchant.php apply REVIEW transfer 1 2
php tools/vp3-builder-merchant.php status 2
```

The incoming administrator must be active and may have an empty workspace. A populated destination is refused. Previous publisher, seller, manufacturing and source-library permissions are checked separately for the new account. The new operator can manage the assigned drafts, frozen materials and eligible order records. A private original still requires explicit access. An administrator cannot become the listener or recover their secret through this operation.

## Reverse the latest assignment

```sh
php tools/vp3-builder-merchant.php plan rollback
php tools/vp3-builder-merchant.php apply REVIEW rollback
```

Reverse changes in order, reviewing each step. The restored merchant operator must still be an active administrator with the original creation record. This reverses the mapping and keeps the live register, so orders and units created after the change survive. Rolling back an adoption leaves the original path-based workspace intact. Re-adopt it before using the upgraded host. For a physical move back, keep both sites offline, return the latest consistent data to the old location and check `status` again. Never bring an older writable register online alongside a newer one.

Run `python3 -B tests/vp3-builder-move.py` from the Stoneward checkout with the matching VP3 worker available. It uses disposable accounts, silent recordings, a guest listener, a simulated settlement and four QR slots. It does not contact a payment service or print physical cards.
