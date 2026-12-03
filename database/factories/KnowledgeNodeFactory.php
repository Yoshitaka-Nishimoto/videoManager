<?php

namespace Database\Factories;

use App\Models\KnowledgeNode;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoAnalysis;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeNode>
 */
class KnowledgeNodeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'node_type' => KnowledgeNode::TYPE_CONCEPT,
            'title' => fake()->realText(20),
            'description' => fake()->realText(100),
            'status' => KnowledgeNode::STATUS_CANDIDATE,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_AI,
        ];
    }

    /**
     * A node representing a video.
     */
    public function forVideo(?Video $video = null): static
    {
        return $this->state(fn (array $attributes) => [
            'node_type' => KnowledgeNode::TYPE_VIDEO,
            'video_id' => $video ?? Video::factory(),
            'status' => KnowledgeNode::STATUS_CONFIRMED,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
        ]);
    }

    /**
     * A node representing an analysis version.
     */
    public function forAnalysis(?VideoAnalysis $analysis = null): static
    {
        return $this->state(fn (array $attributes) => [
            'node_type' => KnowledgeNode::TYPE_ANALYSIS,
            'video_analysis_id' => $analysis ?? VideoAnalysis::factory(),
            'status' => KnowledgeNode::STATUS_CONFIRMED,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
        ]);
    }

    /**
     * A design decision node.
     */
    public function decision(): static
    {
        return $this->state(fn (array $attributes) => [
            'node_type' => KnowledgeNode::TYPE_DECISION,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
        ]);
    }

    /**
     * An implementation node.
     */
    public function implementation(): static
    {
        return $this->state(fn (array $attributes) => [
            'node_type' => KnowledgeNode::TYPE_IMPLEMENTATION,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
        ]);
    }

    /**
     * A dated event node (public_docs/context_tables.md).
     */
    public function event(string $occurredAt = '2026-10-04', string $kind = KnowledgeNode::EVENT_INCIDENT, string $precision = KnowledgeNode::PRECISION_DAY): static
    {
        return $this->state(fn (array $attributes) => [
            'node_type' => KnowledgeNode::TYPE_EVENT,
            'event_kind' => $kind,
            'occurred_at' => $occurredAt,
            'occurred_precision' => $precision,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
        ]);
    }

    /**
     * Indicate that a person has confirmed the node.
     */
    public function confirmed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => KnowledgeNode::STATUS_CONFIRMED,
            'confirmed_by' => User::factory(),
            'confirmed_at' => now(),
        ]);
    }
}
