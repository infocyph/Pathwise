Upgrade from 4.2.1 to 4.3
=========================

Pathwise 4.3 is an intentionally compatibility-breaking minor release.
Review the dependency and storage configuration changes before deploying.

Dependency requirements
-----------------------

.. list-table::
   :header-rows: 1

   * - Component
     - 4.3 requirement
   * - PHP
     - 8.4 or later; hosted matrix 8.4, 8.5, 8.6
   * - PHP extensions
     - fileinfo, filter
   * - Flysystem
     - ^3.36
   * - Flysystem Local
     - ^3.35.3
   * - MIME type detection
     - 1.17 or later compatible with Flysystem
   * - PSR log
     - ^3.0.2
   * - Optional Runwire
     - ^4.0.1 (Runwire 3 integration retired)
   * - Optional SFTP
     - phpseclib/phpseclib ^4.0.4

Upgrade the application dependency graph and check its audit:

.. code-block:: bash

   composer require infocyph/pathwise:^4.3
   composer audit
   composer check-platform-reqs

If the application uses SFTP, remove legacy Flysystem SFTP packages from
its requirements, resolve any phpseclib 3 consumers, and install phpseclib 4
with the Pathwise upgrade. Do not force incompatible dependency resolution.

Breaking storage configuration changes
--------------------------------------

The old ``sftp-v2``, ``sftp2``, ``sftp-v3`` and ``sftp3`` names now fail
explicitly. Replace them with ``sftp`` and the new constructor arguments.
Do not reuse old positional arguments unchanged.

.. code-block:: php

   use Infocyph\Pathwise\Storage\StorageFactory;

   $filesystem = StorageFactory::createFilesystem([
       'driver' => 'sftp',
       'constructor' => [
           $host, $username, $passwordOrPrivateKey,
           $trustedSha256HostFingerprint, '/data', 22, 10,
       ],
   ]);

The host fingerprint must be independently verified, not learned from an
untrusted initial connection. The native adapter is a temporary exception
to the upstream adapter policy until a maintained phpseclib 4-compatible
Flysystem adapter is qualified. See :doc:`storage-adapters`.

The optional Runwire integration now targets major version 4. Upgrade the
host runtime and follow its migration guide before forwarding borrowed
execution contexts. Pathwise does not install Runwire in ordinary production
use.

Behavioral changes
------------------

* CSV records are read and written using bounded native streams. Logical
  records include quoted multiline data and genuine blank records; physical
  line counts are separate.
* Owned stream cleanup accounts for adapters that close streams themselves.
  A failed remote writer/archive publication retains its failure state;
  reconcile destination state before opening a fresh operation.
* Direct-local upload publication requires atomic no-replacement hard-link
  support. Unsupported filesystems fail closed; no overwriting fallback.
* Remote uploads verify exact length and streamed SHA-256 rather than trusting
  provider metadata. Failed copy/move settlement is uncertain; do not blindly
  retry or remove a possibly published object. Use exclusive staging namespaces.
* Chunk session IDs preserve their validated spelling, including ``0``.
  Finish or safely migrate legacy ``0`` sessions before upgrading; the old
  staging name ``upload`` may be ambiguous. Use portable unique session IDs.
* Explicit absolute symlink root aliases are allowed only while they resolve
  to the originally configured canonical root.

Deployment checks
-----------------

Run application integration tests against the actual provider, SDK versions,
storage permissions and topology. A supported driver registration is not
proof of provider fault recovery, atomic replacement or distributed locking.
Use server-enforced confinement for SFTP and local staging for untrusted
uploads. See :doc:`upload-processing`, :doc:`storage-contracts` and
:doc:`trust-boundaries` for recovery and ownership limits.

For the 4.0 API migration, see :doc:`migration-4.0`.
