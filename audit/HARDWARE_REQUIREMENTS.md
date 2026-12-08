# Enterprise Hardware & Infrastructure Requirements (1M–10M Subscribers)

**Scope:** Production sizing guidelines for Citus database cluster, FreeRADIUS AAA nodes, Laravel BSS/OSS application nodes, Redis, ClickHouse, and RabbitMQ.

---

## 1. Sizing Tiers

### Tier 1: Pilot / Small ISP (Up to 50,000 Subscribers)
- **App Nodes (Laravel)**: 2x 4 vCPU, 16GB RAM
- **Database (PostgreSQL / Citus Single Node)**: 1x 8 vCPU, 32GB RAM, NVMe SSD
- **RADIUS AAA (FreeRADIUS)**: 2x 2 vCPU, 8GB RAM (Active-Active behind Load Balancer)
- **Redis & Cache**: 1x 4 vCPU, 8GB RAM

### Tier 2: Mid-Size ISP (50,000 to 500,000 Subscribers)
- **App Nodes (Laravel)**: 4x 8 vCPU, 32GB RAM
- **Database Cluster (Citus 1 Coordinator + 2 Workers)**: 3x 16 vCPU, 64GB RAM, High-IOPS NVMe
- **RADIUS AAA Cluster**: 4x 4 vCPU, 16GB RAM
- **ClickHouse & Redis**: 2x 8 vCPU, 32GB RAM

### Tier 3: Enterprise Carrier (1,000,000 to 10,000,000 Subscribers)
- **App Nodes (Laravel / API / Queues)**: 16x 16 vCPU, 64GB RAM (Auto-scaling Kubernetes pods)
- **Citus Database Cluster (1 Coordinator + 8+ Workers)**: 9+ nodes, 32 vCPU, 128GB RAM, Enterprise NVMe Storage, Dedicated 10GbE interconnects
- **RADIUS AAA Cluster**: 8+ nodes, 8 vCPU, 32GB RAM, Anycast IP routing
- **ClickHouse Analytics Cluster**: 3+ nodes for high-throughput IPDR/radacct log retention
- **Message Broker (RabbitMQ Cluster)**: 3-node clustered quorum queues

---

## 2. Storage & Network Specifications
- **Database Storage**: Enterprise NVMe SSDs with RAID 10, minimum 10,000 IOPS per worker node.
- **Network**: Dual-bonded 10GbE interfaces for inter-node Citus replication and BNG-to-RADIUS AAA signaling.
